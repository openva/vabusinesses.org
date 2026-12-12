<?php

/**
 * Build the data behind the map: a per-locality summary, and one file of
 * coordinates per locality.
 *
 * Nearly a million businesses are registered and not expired, of which about
 * two thirds have been geocoded. Shipping those to a browser as one file would
 * be tens of megabytes, so the work is split:
 *
 *   data/map/summary.json    one row per locality, for the choropleth
 *   data/map/<fips>.json     the points in that locality, fetched on demand
 *
 * Coordinates are stored as integers scaled by 1000 -- three decimal places,
 * about 110 metres -- in a flat array rather than as pairs. At the zoom levels
 * this map is read at, the precision is invisible, and the encoding costs about
 * 12 bytes per point instead of 36.
 *
 * Points are grouped by location rather than by business: three quarters of
 * businesses share an address with another, so one marker each would stack them
 * unclickably. "i" holds the identifiers at each location, so i[n] belongs to
 * the coordinate pair at p[2n] and p[2n+1].
 *
 * Usage: php scripts/build-map-data.php
 */

/*
 * Every mapped business's identifier is held, grouped by location, until the
 * files are written -- more than the 128 MB some CLI builds default to.
 */
ini_set('memory_limit', '1G');

$root = dirname(__DIR__);
$output = $root . '/data/map';

/*
 * Records that are ACTIVE or PENDINACT. PENDINACT means a business is behind on
 * its fees or annual report but is still registered -- not expired.
 */
$statuses = "('ACTIVE', 'PENDINACT')";

$tables = array('corp', 'llc', 'lp', 'gp', 'bt', 'psa');

/* ------------------------------------------------------------ boundaries */

/*
 * Counties and independent cities only. Towns lie within counties, and the map is
 * a choropleth of the 133 localities that between them cover the state exactly
 * once; it draws them from municipalities.geojson, a generalised copy of the same
 * Census boundaries, keyed by the same FIPS codes.
 *
 * Points are assigned against the full-resolution boundaries.geojson rather than
 * that generalised file, and with holes honoured, so that the map's counts agree
 * with the per-locality downloads (scripts/build-locality-files.php). Ignoring
 * holes put every business in Charlottesville into Albemarle County too -- and
 * whichever of the two came first in the file kept them.
 */
require $root . '/includes/class.Boundaries.php';

try
{
    $boundaries = new Boundaries($root . '/boundaries.geojson', function ($properties) {
        return $properties['type'] !== 'town';
    });
}
catch (RuntimeException $e)
{
    fwrite(STDERR, 'build-map-data.php: ' . $e->getMessage() . "\n");
    exit(1);
}

$localities = array();

foreach ($boundaries->properties as $n => $properties)
{
    $bbox = $boundaries->bbox($n);

    $localities[$properties['county']] = array(
        'name'   => $properties['name'],
        'centre' => array(
            round(($bbox[0] + $bbox[2]) / 2, 4),
            round(($bbox[1] + $bbox[3]) / 2, 4),
        ),
    );
}

echo 'Loaded ' . count($localities) . " locality boundaries\n";

/* -------------------------------------------------------------- database */

/*
 * Coordinates are read from the Latitude and Longitude columns, which
 * scripts/geocode-businesses.php fills from data/addresses.db while the database
 * is being built.
 */
$business_db = $root . '/data/vabusinesses.sqlite';

if (!is_readable($business_db))
{
    fwrite(STDERR, "build-map-data.php: data/vabusinesses.sqlite not found\n");
    exit(1);
}

$db = new SQLite3($business_db, SQLITE3_OPEN_READONLY);

if (!is_dir($output))
{
    mkdir($output, 0755, TRUE);
}

$locations = array();
$total = $located = $unlocated = 0;

foreach ($tables as $table)
{
    /*
     * GROUP BY, not DISTINCT: the SCC ships several rows for the same entity --
     * about 30,000 of them across these tables -- and they are not always
     * byte-identical, so DISTINCT over the whole row would keep them all. One
     * row per EntityID is what makes the counts mean "businesses".
     */
    $result = $db->query(
        'SELECT EntityID, Latitude, Longitude
        FROM ' . $table . '
        WHERE Status IN ' . $statuses . '
        AND Street1 <> ""
        AND City <> ""
        GROUP BY EntityID'
    );

    while ($row = $result->fetchArray(SQLITE3_ASSOC))
    {
        $total++;

        if ($row['Latitude'] === NULL || $row['Longitude'] === NULL)
        {
            continue;
        }

        $point = array(
            'latitude'  => (float) $row['Latitude'],
            'longitude' => (float) $row['Longitude'],
        );

        /*
         * Counties and cities do not overlap, so a point is in one at most.
         */
        $found = $boundaries->locate($point['longitude'], $point['latitude']);
        $fips = empty($found) ? NULL : $boundaries->properties[$found[0]]['county'];

        if ($fips === NULL)
        {
            /*
             * Out-of-state addresses, mostly: a Virginia business may register
             * from anywhere. They have coordinates but no Virginia locality.
             */
            $unlocated++;
            continue;
        }

        /*
         * Group by rounded coordinate. Three quarters of businesses share an
         * address with at least one other -- office buildings, registered agent
         * offices, shopping centres -- and drawing one marker each stacks them
         * so that only the topmost can be clicked. One marker per location, with
         * every business at that location behind it, is both usable and smaller:
         * Fairfax drops from 31,644 markers to 13,007.
         */
        $key = ((int) round($point['latitude'] * 1000))
            . ',' . ((int) round($point['longitude'] * 1000));

        $identifier = trim($row['EntityID']);

        /*
         * Keyed by identifier rather than appended, so that an entity listed in
         * more than one table still appears once at a given location.
         */
        $locations[$fips][$key][$identifier] = TRUE;

        $located++;
    }

    echo '  ' . $table . ": $located located so far\n";
}

/* ---------------------------------------------------------------- output */

$summary = array();

foreach ($localities as $fips => $locality)
{
    $places = $locations[$fips] ?? array();

    /*
     * The headline number is businesses, not locations: "31,644 businesses in
     * Fairfax County" is the useful figure, even though they are drawn as 13,007
     * markers.
     */
    $count = 0;

    foreach ($places as $identifiers)
    {
        $count += count($identifiers);
    }


    $summary[] = array(
        'fips'   => $fips,
        'name'   => $locality['name'],
        'count'  => $count,
        'centre' => $locality['centre'],
    );

    if ($count === 0)
    {
        continue;
    }

    /*
     * "p" holds one coordinate pair per location, flat; "i" holds the
     * identifiers at each, so i[n] belongs to the location at p[2n], p[2n+1].
     */
    $coordinates = array();
    $identifiers = array();

    foreach ($places as $key => $list)
    {
        $pair = explode(',', $key);

        $coordinates[] = (int) $pair[0];
        $coordinates[] = (int) $pair[1];
        $identifiers[] = array_keys($list);
    }

    file_put_contents(
        $output . '/' . $fips . '.json',
        json_encode(array(
            'n' => $count,
            'p' => $coordinates,
            'i' => $identifiers,
        ))
    );
}

usort($summary, function ($a, $b) { return $b['count'] - $a['count']; });

file_put_contents(
    $output . '/summary.json',
    json_encode(array(
        'built'  => date('c'),
        'total'  => $located,
        'places' => $summary,
    ))
);

/*
 * Counted from the deduplicated structure rather than from the loop, so that an
 * entity appearing in more than one table is not counted twice.
 */
$mapped = 0;

foreach ($locations as $places)
{
    foreach ($places as $identifiers)
    {
        $mapped += count($identifiers);
    }
}

printf(
    "\n%s rows considered, %s businesses mapped, %s outside Virginia\n",
    number_format($total),
    number_format($mapped),
    number_format($unlocated)
);
printf("Wrote %s of map data to data/map/\n", human_size(array_sum(array_map(
    function ($f) { return filesize($f); },
    glob($output . '/*.json')
))));

function human_size($bytes)
{
    if ($bytes >= 1048576)
    {
        return round($bytes / 1048576, 1) . ' MB';
    }

    return round($bytes / 1024) . ' KB';
}
