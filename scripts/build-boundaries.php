<?php

/**
 * Generate boundaries.geojson: every Virginia county, independent city and
 * incorporated town, at full Census TIGER resolution.
 *
 * These are the boundaries that scripts/build-locality-files.php sorts businesses
 * into. They are kept apart from municipalities.geojson, which is a generalised
 * cartographic file -- Charlottesville is drawn with 180 vertices -- and is right
 * for a choropleth but wrong for deciding which side of a city line a building is
 * on. TIGER draws the same boundary with several thousand.
 *
 * Towns come from the place file, which also holds cities (duplicating the county
 * file) and census-designated places (which are not municipalities and have no
 * government). Only LSAD 43, "town", is taken from it.
 *
 * Both inputs are shapefiles, read directly so that this needs no GDAL:
 *
 *   https://www2.census.gov/geo/tiger/TIGER2025/COUNTY/tl_2025_us_county.zip
 *   https://www2.census.gov/geo/tiger/TIGER2025/PLACE/tl_2025_51_place.zip
 *
 * Unzip each and pass the .shp; the .dbf and .shx are expected beside it.
 *
 * Usage: php scripts/build-boundaries.php <county .shp> <place .shp>
 */

if ($argc !== 3)
{
    fwrite(STDERR, "Usage: php scripts/build-boundaries.php <county .shp> <place .shp>\n");
    exit(1);
}

$root = dirname(__DIR__);
$target = $root . '/boundaries.geojson';

/* ------------------------------------------------------------ shapefiles */

/**
 * Read a dBase table into a list of associative arrays, one per record.
 */
function read_dbf($path)
{
    $data = @file_get_contents($path);

    if ($data === FALSE)
    {
        fail("cannot read $path");
    }

    $header = unpack('Cversion/x3/Vrecords/vheader_length/vrecord_length', $data);

    $fields = array();

    for ($offset = 32; $data[$offset] !== "\x0D"; $offset += 32)
    {
        $fields[] = array(
            'name'   => rtrim(substr($data, $offset, 11), "\0"),
            'length' => ord($data[$offset + 16]),
        );
    }

    $records = array();

    for ($i = 0; $i < $header['records']; $i++)
    {
        $position = $header['header_length'] + $i * $header['record_length'];

        /*
         * The first byte of each record is a deletion flag.
         */
        $position++;

        $record = array();

        foreach ($fields as $field)
        {
            $record[$field['name']] = trim(substr($data, $position, $field['length']));
            $position += $field['length'];
        }

        $records[] = $record;
    }

    return $records;
}

/**
 * Read the geometry of record $index from a polygon shapefile, as a list of rings.
 *
 * The .shx holds each record's byte offset, which spares reading the national
 * county file -- 130 MB -- to reach Virginia's 133 records.
 */
function read_shape($shp, $shx, $index)
{
    fseek($shx, 100 + $index * 8);
    $entry = unpack('Noffset/Nlength', fread($shx, 8));

    /*
     * Offsets and lengths are in 16-bit words. The 8-byte record header precedes
     * the content.
     */
    fseek($shp, $entry['offset'] * 2 + 8);
    $content = fread($shp, $entry['length'] * 2);

    $type = unpack('V', $content)[1];

    if ($type === 0)
    {
        return array();
    }

    if ($type !== 5)
    {
        fail("record $index has shape type $type; expected 5 (polygon)");
    }

    $counts = unpack('Vparts/Vpoints', $content, 36);
    $parts = array_values(unpack('V' . $counts['parts'], $content, 44));
    $parts[] = $counts['points'];

    $coordinates = array_values(unpack('e' . ($counts['points'] * 2), $content, 44 + $counts['parts'] * 4));

    $rings = array();

    for ($p = 0; $p < $counts['parts']; $p++)
    {
        $ring = array();

        for ($i = $parts[$p]; $i < $parts[$p + 1]; $i++)
        {
            /*
             * Six decimal places is about 11 cm, finer than the boundaries are
             * surveyed to, and it halves the file.
             */
            $ring[] = array(
                round($coordinates[$i * 2], 6),
                round($coordinates[$i * 2 + 1], 6),
            );
        }

        $rings[] = simplify($ring);
    }

    return $rings;
}

/**
 * Drop the vertices that move a ring by less than about a metre.
 *
 * TIGER traces every inlet of the Chesapeake shoreline, which makes the coastal
 * counties most of a 13 MB file. Douglas-Peucker at a one-metre tolerance brings
 * that to 6 MB while moving no boundary by more than a metre -- a tenth of the error in
 * the geocoded points being tested against it.
 */
function simplify($ring, $tolerance = 0.00001)
{
    $count = count($ring);

    if ($count < 5)
    {
        return $ring;
    }

    $keep = array_fill(0, $count, FALSE);
    $keep[0] = $keep[$count - 1] = TRUE;

    /*
     * A ring's first and last points are the same, so the first pass needs a
     * second anchor: the vertex farthest from the first.
     */
    $far = 0;
    $distance = 0;

    for ($i = 1; $i < $count - 1; $i++)
    {
        $d = hypot($ring[$i][0] - $ring[0][0], $ring[$i][1] - $ring[0][1]);

        if ($d > $distance)
        {
            $distance = $d;
            $far = $i;
        }
    }

    $keep[$far] = TRUE;
    $stack = array(array(0, $far), array($far, $count - 1));

    while ($stack)
    {
        list($first, $last) = array_pop($stack);

        $ax = $ring[$first][0];
        $ay = $ring[$first][1];
        $dx = $ring[$last][0] - $ax;
        $dy = $ring[$last][1] - $ay;
        $length = hypot($dx, $dy);

        $index = NULL;
        $max = $tolerance;

        for ($i = $first + 1; $i < $last; $i++)
        {
            $d = $length == 0
                ? hypot($ring[$i][0] - $ax, $ring[$i][1] - $ay)
                : abs($dy * ($ring[$i][0] - $ax) - $dx * ($ring[$i][1] - $ay)) / $length;

            if ($d > $max)
            {
                $max = $d;
                $index = $i;
            }
        }

        if ($index !== NULL)
        {
            $keep[$index] = TRUE;
            $stack[] = array($first, $index);
            $stack[] = array($index, $last);
        }
    }

    $simplified = array();

    foreach ($ring as $i => $point)
    {
        if ($keep[$i])
        {
            $simplified[] = $point;
        }
    }

    /*
     * A sliver can simplify to a line, which is not a ring at all.
     */
    return count($simplified) >= 4 ? $simplified : $ring;
}

/**
 * Twice the signed area of a ring: negative when it runs clockwise.
 */
function signed_area($ring)
{
    $sum = 0;
    $count = count($ring);

    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++)
    {
        $sum += ($ring[$j][0] - $ring[$i][0]) * ($ring[$j][1] + $ring[$i][1]);
    }

    return $sum;
}

function point_in_ring($x, $y, $ring)
{
    $inside = FALSE;
    $count = count($ring);

    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++)
    {
        if ((($ring[$i][1] > $y) !== ($ring[$j][1] > $y))
            && ($x < ($ring[$j][0] - $ring[$i][0]) * ($y - $ring[$i][1]) / ($ring[$j][1] - $ring[$i][1]) + $ring[$i][0]))
        {
            $inside = !$inside;
        }
    }

    return $inside;
}

/**
 * Turn a shapefile's flat list of rings into GeoJSON polygons.
 *
 * A shapefile marks outer rings by running them clockwise and holes by running
 * them anticlockwise, but does not say which hole belongs to which outer ring.
 * Each hole is given to the smallest outer ring that contains it. GeoJSON wants
 * the opposite winding, so every ring is reversed.
 *
 * The holes matter: Albemarle County is a ring around Charlottesville, and a
 * county drawn without its hole would claim every business in the city.
 */
function assemble($rings)
{
    $outers = $holes = array();

    foreach ($rings as $ring)
    {
        if (signed_area($ring) < 0)
        {
            $outers[] = array('ring' => $ring, 'area' => -signed_area($ring), 'holes' => array());
        }
        else
        {
            $holes[] = $ring;
        }
    }

    foreach ($holes as $hole)
    {
        /*
         * Tested by how many of the hole's vertices each outer ring contains,
         * not by its first vertex alone: a hole can share vertices with its outer
         * ring -- one in Washington County does -- and a vertex on the line falls
         * either way.
         */
        $owner = NULL;
        $best = 0;

        foreach ($outers as $n => $outer)
        {
            $inside = 0;

            foreach ($hole as $point)
            {
                $inside += point_in_ring($point[0], $point[1], $outer['ring']) ? 1 : 0;
            }

            if ($inside > $best
                || ($inside === $best && $inside > 0 && $outer['area'] < $outers[$owner]['area']))
            {
                $owner = $n;
                $best = $inside;
            }
        }

        if ($owner === NULL)
        {
            fail('a hole lies outside every outer ring');
        }

        $outers[$owner]['holes'][] = $hole;
    }

    $polygons = array();

    foreach ($outers as $outer)
    {
        $polygon = array(array_reverse($outer['ring']));

        foreach ($outer['holes'] as $hole)
        {
            $polygon[] = array_reverse($hole);
        }

        $polygons[] = $polygon;
    }

    if (count($polygons) === 1)
    {
        return array('type' => 'Polygon', 'coordinates' => $polygons[0]);
    }

    return array('type' => 'MultiPolygon', 'coordinates' => $polygons);
}

/**
 * The features in a shapefile that $keep accepts.
 */
function read_features($shp_path, $keep)
{
    $base = preg_replace('/\.shp$/i', '', $shp_path);

    $records = read_dbf($base . '.dbf');

    $shp = @fopen($base . '.shp', 'rb');
    $shx = @fopen($base . '.shx', 'rb');

    if ($shp === FALSE || $shx === FALSE)
    {
        fail("cannot open $base.shp and $base.shx");
    }

    $features = array();

    foreach ($records as $index => $record)
    {
        if (!$keep($record))
        {
            continue;
        }

        $rings = read_shape($shp, $shx, $index);

        if (empty($rings))
        {
            continue;
        }

        $features[] = array('record' => $record, 'geometry' => assemble($rings));
    }

    return $features;
}

function fail($message)
{
    fwrite(STDERR, "build-boundaries.php: $message\n");
    exit(1);
}

/**
 * A filename-safe name: "Richmond city" becomes "richmond-city", which keeps it
 * apart from "richmond-county".
 */
function slug($name)
{
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
}

/* ---------------------------------------------------------------- build */

$output = array();

/*
 * Counties and independent cities. In Virginia's county file, LSAD 06 is a
 * county and 25 is a city; there is nothing else.
 */
$counties = read_features($argv[1], function ($record) {
    return $record['STATEFP'] === '51';
});

foreach ($counties as $county)
{
    $record = $county['record'];

    $output[] = array(
        'type' => 'Feature',
        'properties' => array(
            'geoid'  => $record['GEOID'],
            'name'   => preg_replace('/\bcity\b/', 'City', $record['NAMELSAD']),
            'type'   => $record['LSAD'] === '25' ? 'city' : 'county',
            'slug'   => slug($record['NAMELSAD']),
            'county' => $record['COUNTYFP'],
        ),
        'geometry' => $county['geometry'],
    );
}

/*
 * Incorporated towns. A town is part of its county -- a business in Scottsville
 * is also in Albemarle -- so towns overlap counties rather than being cut out of
 * them. The county a town is listed under is the one containing its Census
 * interior point; a handful straddle a line, and are listed under the county
 * holding most of them.
 */
$towns = read_features($argv[2], function ($record) {
    return $record['STATEFP'] === '51' && $record['LSAD'] === '43';
});

foreach ($towns as $town)
{
    $record = $town['record'];

    $x = (float) $record['INTPTLON'];
    $y = (float) $record['INTPTLAT'];

    $parent = NULL;

    foreach ($counties as $county)
    {
        $polygons = $county['geometry']['type'] === 'Polygon'
            ? array($county['geometry']['coordinates'])
            : $county['geometry']['coordinates'];

        foreach ($polygons as $polygon)
        {
            if (!point_in_ring($x, $y, $polygon[0]))
            {
                continue;
            }

            for ($h = 1; $h < count($polygon); $h++)
            {
                if (point_in_ring($x, $y, $polygon[$h]))
                {
                    continue 2;
                }
            }

            $parent = $county['record']['COUNTYFP'];
            break 2;
        }
    }

    if ($parent === NULL)
    {
        fail('no county contains ' . $record['NAMELSAD']);
    }

    $output[] = array(
        'type' => 'Feature',
        'properties' => array(
            'geoid'  => $record['GEOID'],
            'name'   => preg_replace('/\btown\b/', 'Town', $record['NAMELSAD']),
            'type'   => 'town',
            'slug'   => slug($record['NAMELSAD']),
            'county' => $parent,
        ),
        'geometry' => $town['geometry'],
    );
}

$count_of = array_count_values(array_map(function ($f) { return $f['properties']['type']; }, $output));

/*
 * Virginia has 95 counties, 38 cities and about 190 towns. Anything far from that
 * is the wrong file, not a change in Virginia.
 */
if (($count_of['county'] ?? 0) !== 95 || ($count_of['city'] ?? 0) !== 38 || ($count_of['town'] ?? 0) < 150)
{
    fail('unexpected counts: ' . json_encode($count_of));
}

$slugs = array_map(function ($f) { return $f['properties']['slug']; }, $output);

if (count($slugs) !== count(array_unique($slugs)))
{
    fail('two localities share a name: ' . implode(', ', array_keys(array_filter(array_count_values($slugs), function ($n) { return $n > 1; }))));
}

usort($output, function ($a, $b) { return strcmp($a['properties']['slug'], $b['properties']['slug']); });

/*
 * One feature per line, so that a boundary change shows in a diff as the
 * localities it affected rather than as one enormous changed line.
 */
$lines = array_map(function ($feature) {
    return json_encode($feature, JSON_UNESCAPED_SLASHES);
}, $output);

if (file_put_contents($target, "{\"type\":\"FeatureCollection\",\"features\":[\n" . implode(",\n", $lines) . "\n]}\n") === FALSE)
{
    fail("cannot write $target");
}

printf(
    "Wrote %d counties, %d cities and %d towns to boundaries.geojson (%s MB)\n",
    $count_of['county'],
    $count_of['city'],
    $count_of['town'],
    round(filesize($target) / 1048576, 1)
);
