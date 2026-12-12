<?php

/**
 * Build one CSV per Virginia county, independent city and incorporated town,
 * listing every business whose principal office lies inside it.
 *
 *   data/localities/<slug>.csv    e.g. albemarle-county.csv, scottsville-town.csv
 *   data/localities/index.json    what each file is, and how many rows it holds
 *
 * Businesses are placed by their coordinates, tested against the boundaries in
 * boundaries.geojson, never by the City field of their address. The two disagree
 * constantly: a "Charlottesville" mailing address is as likely to be in Albemarle
 * County as in the city, a "Richmond" one in Henrico or Chesterfield, and no
 * mailing address names a town like Scottsville's neighbours. A business whose
 * address has not been geocoded is in no locality file -- it is still in the
 * statewide files.
 *
 * Towns are part of their counties, so a business in Scottsville appears in both
 * scottsville-town.csv and albemarle-county.csv. Independent cities are not part
 * of any county, so a business in Charlottesville appears in charlottesville-city.csv
 * alone.
 *
 * Every entity type is included, in one file, distinguished by EntityType, and
 * every status: Status says whether a business is still active. The columns are
 * the union of the per-type files' columns, blank where a type lacks one.
 *
 * Run after the database has been geocoded (scripts/geocode-businesses.php),
 * since the coordinates are what it reads.
 *
 * Usage: php scripts/build-locality-files.php [path to sqlite file]
 */

/*
 * The prepared boundaries and the per-coordinate cache come to about 250 MB --
 * more than the 128 MB some CLI builds default to.
 */
ini_set('memory_limit', '1G');

$root = dirname(__DIR__);
$business_db = $argv[1] ?? ($root . '/data/vabusinesses.sqlite');
$output = $root . '/data/localities';

$types = array(
    'corp' => 'Corporation',
    'llc'  => 'Limited liability company',
    'lp'   => 'Limited partnership',
    'gp'   => 'General partnership',
    'bt'   => 'Business trust',
    'psa'  => 'Public service authority',
);

function fail($message)
{
    fwrite(STDERR, "build-locality-files.php: $message\n");
    exit(1);
}

/* ------------------------------------------------------------ boundaries */

require $root . '/includes/class.Boundaries.php';

try
{
    $boundaries = new Boundaries($root . '/boundaries.geojson');
}
catch (RuntimeException $e)
{
    fail($e->getMessage());
}

echo 'Loaded ' . count($boundaries->properties) . " locality boundaries\n";

/* -------------------------------------------------------------- database */

if (!is_readable($business_db))
{
    fail("$business_db not found");
}

/*
 * Which business is in which locality is written to a scratch database beside
 * the businesses, so that each locality's file can be produced by a join and
 * streamed out, rather than holding a million rows in memory or three hundred
 * files open at once.
 */
$scratch = tempnam(sys_get_temp_dir(), 'vabusinesses-localities-');

register_shutdown_function(function () use ($scratch) {
    @unlink($scratch);
});

$db = new SQLite3($scratch);
$db->exec('PRAGMA journal_mode = OFF');
$db->exec('PRAGMA synchronous = OFF');
$db->exec('ATTACH DATABASE ' . "'" . SQLite3::escapeString($business_db) . "'" . ' AS b');
$db->exec('CREATE TABLE placement (locality INTEGER, entity TEXT, source TEXT, row INTEGER)');

/*
 * The output columns: every column in any entity table, in the order they first
 * appear, after the identifier and type.
 */
$present = array();
$columns = array();

foreach (array_keys($types) as $table)
{
    $info = $db->query('PRAGMA b.table_info(' . $table . ')');
    $found = FALSE;

    while ($column = $info->fetchArray(SQLITE3_ASSOC))
    {
        $found = TRUE;
        $columns[$column['name']] = TRUE;
        $present[$table][$column['name']] = TRUE;
    }

    /*
     * General partnerships, business trusts and public service authorities are
     * optional in the SCC archive; see scripts/update.sh.
     */
    if (!$found)
    {
        echo "  $table: not in this database, skipping\n";
        unset($types[$table]);
    }
}

if (!isset($types['corp'], $types['llc']))
{
    fail("$business_db has no corp or llc table");
}

unset($columns['EntityID']);
$columns = array_merge(array('EntityID', 'EntityType'), array_keys($columns));

/* ------------------------------------------------------------- placement */

$insert = $db->prepare('INSERT INTO placement VALUES (:locality, :entity, :source, :row)');

/*
 * Three quarters of businesses share their coordinates with another, so each
 * distinct point is tested once and the answer reused.
 */
$cache = array();
$placed = $unplaced = 0;

$db->exec('BEGIN');

foreach (array_keys($types) as $table)
{
    /*
     * The SCC ships some entities more than once -- 35,000 corporations -- in
     * rows that never differ in address. The first of each is the one used.
     */
    $result = $db->query(
        'SELECT MIN(rowid) AS row, EntityID, Latitude, Longitude
        FROM b.' . $table . '
        WHERE Latitude IS NOT NULL
        AND Longitude IS NOT NULL
        GROUP BY EntityID'
    );

    if ($result === FALSE)
    {
        fail("cannot read $table");
    }

    $count = 0;

    while ($row = $result->fetchArray(SQLITE3_ASSOC))
    {
        $x = (float) $row['Longitude'];
        $y = (float) $row['Latitude'];
        $key = $x . ',' . $y;

        if (!isset($cache[$key]))
        {
            $cache[$key] = $boundaries->locate($x, $y);
        }

        if (empty($cache[$key]))
        {
            /*
             * Out of state, mostly: a Virginia entity may have its office
             * anywhere.
             */
            $unplaced++;
            continue;
        }

        foreach ($cache[$key] as $n)
        {
            $insert->bindValue(':locality', $n, SQLITE3_INTEGER);
            $insert->bindValue(':entity', $row['EntityID'], SQLITE3_TEXT);
            $insert->bindValue(':source', $table, SQLITE3_TEXT);
            $insert->bindValue(':row', $row['row'], SQLITE3_INTEGER);
            $insert->execute();
            $insert->reset();
        }

        $placed++;
        $count++;
    }

    echo '  ' . $table . ': ' . number_format($count) . " placed in Virginia\n";
}

$db->exec('COMMIT');

/*
 * Nothing placed means the database was never geocoded -- data/addresses.db was
 * missing or empty when it was built -- not that Virginia has no businesses.
 * Replacing last week's files with three hundred empty ones would be worse than
 * leaving them.
 */
if ($placed === 0)
{
    fail('no business has coordinates in Virginia; keeping the existing locality files');
}

$db->exec('CREATE INDEX placement_locality ON placement (locality, source)');

/* ---------------------------------------------------------------- output */

/*
 * Written to a fresh directory and swapped in whole, so the site never offers a
 * half-written set, and a locality that has ceased to exist does not linger.
 */
$building = $output . '.new';

if (is_dir($building))
{
    array_map('unlink', glob($building . '/*'));
}
elseif (!mkdir($building, 0755, TRUE))
{
    fail("cannot create $building");
}

/*
 * One SELECT per entity type, each yielding the full column list: a column that
 * type lacks is blank. Quoted throughout, since the SCC's names include spaces
 * and hyphens ("Status Date", "RA-Name").
 */
$selects = array();

foreach ($types as $table => $label)
{
    $fields = array();

    foreach ($columns as $column)
    {
        if ($column === 'EntityType')
        {
            $fields[] = "'" . SQLite3::escapeString($label) . "'";
        }
        elseif (isset($present[$table][$column]))
        {
            $fields[] = 'e."' . str_replace('"', '""', $column) . '"';
        }
        else
        {
            $fields[] = "''";
        }
    }

    $selects[] = 'SELECT ' . implode(', ', $fields) . '
        FROM placement p
        JOIN b.' . $table . ' e ON e.rowid = p.row
        WHERE p.locality = :locality AND p.source = \'' . $table . '\'';
}

$statement = $db->prepare(implode("\nUNION ALL\n", $selects) . "\nORDER BY 3, 1");

if ($statement === FALSE)
{
    fail('cannot prepare the export query: ' . $db->lastErrorMsg());
}

$index = array();

foreach ($boundaries->properties as $n => $properties)
{
    $file = $building . '/' . $properties['slug'] . '.csv';

    $handle = fopen($file, 'w');

    if ($handle === FALSE)
    {
        fail("cannot write $file");
    }

    fputcsv($handle, $columns, ',', '"', '');

    $statement->bindValue(':locality', $n, SQLITE3_INTEGER);
    $result = $statement->execute();

    $rows = 0;

    while ($row = $result->fetchArray(SQLITE3_NUM))
    {
        fputcsv($handle, $row, ',', '"', '');
        $rows++;
    }

    $result->finalize();
    $statement->reset();
    fclose($handle);

    $index[] = array(
        'slug'   => $properties['slug'],
        'name'   => $properties['name'],
        'type'   => $properties['type'],
        'county' => $properties['county'],
        'geoid'  => $properties['geoid'],
        'count'  => $rows,
    );
}

file_put_contents(
    $building . '/index.json',
    json_encode(array('built' => date('c'), 'localities' => $index), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
);

/*
 * Two renames, so the old set is replaced by the new one in an instant rather
 * than file by file.
 */
$previous = $output . '.old';

if (is_dir($previous))
{
    array_map('unlink', glob($previous . '/*'));
    rmdir($previous);
}

if (is_dir($output) && !rename($output, $previous))
{
    fail("cannot move $output aside");
}

if (!rename($building, $output))
{
    fail("cannot move $building into place");
}

if (is_dir($previous))
{
    array_map('unlink', glob($previous . '/*'));
    rmdir($previous);
}

printf(
    "%s businesses placed in Virginia localities, %s geocoded outside Virginia\n",
    number_format($placed),
    number_format($unplaced)
);
printf("Wrote %d locality files to data/localities/\n", count($index));
