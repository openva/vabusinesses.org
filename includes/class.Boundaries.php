<?php

/**
 * Which Virginia localities a point lies in, from the boundaries in
 * boundaries.geojson (see scripts/build-boundaries.php).
 *
 * Holes are honoured. Seventeen localities have them, and they are not edge
 * cases: Albemarle County is a ring around Charlottesville, Fairfax County around
 * Fairfax City, Roanoke County around Salem, Augusta around Staunton and
 * Waynesboro. A test that looks only at outer rings puts every business in those
 * cities in the surrounding county as well.
 *
 * Used by scripts/build-map-data.php and scripts/build-locality-files.php, so
 * that the map and the locality downloads agree about where a business is.
 */
class Boundaries
{

    /*
     * Grid cell size, in degrees, for the index that narrows a point down to the
     * few localities near it.
     */
    const CELL = 0.1;

    /*
     * Each locality's properties from the GeoJSON, keyed as $features is.
     */
    public $properties = array();

    private $features = array();
    private $grid = array();

    /**
     * Load boundaries.geojson
     *
     * @param string        $path  the GeoJSON file
     * @param callable|null $keep  given a feature's properties, whether to load it
     */
    function __construct($path, $keep = NULL)
    {
        $geojson = @file_get_contents($path);

        if ($geojson === FALSE)
        {
            throw new RuntimeException("cannot read $path");
        }

        $parsed = json_decode($geojson, TRUE);
        unset($geojson);

        if (!isset($parsed['features']) || !is_array($parsed['features']))
        {
            throw new RuntimeException("$path has no features");
        }

        foreach ($parsed['features'] as $n => $feature)
        {
            if ($keep !== NULL && !$keep($feature['properties']))
            {
                continue;
            }

            $geometry = $feature['geometry'];
            $polygons = $geometry['type'] === 'Polygon'
                ? array($geometry['coordinates'])
                : $geometry['coordinates'];

            $min_x = $min_y = INF;
            $max_x = $max_y = -INF;

            foreach ($polygons as $polygon)
            {
                foreach ($polygon[0] as $point)
                {
                    $min_x = min($min_x, $point[0]);
                    $max_x = max($max_x, $point[0]);
                    $min_y = min($min_y, $point[1]);
                    $max_y = max($max_y, $point[1]);
                }
            }

            $this->properties[$n] = $feature['properties'];
            $this->features[$n] = array(
                'bbox'     => array($min_x, $min_y, $max_x, $max_y),
                'polygons' => array_map(function ($polygon) {
                    return array_map(array('Boundaries', 'prepare_ring'), $polygon);
                }, $polygons),
            );

            for ($gx = (int) floor($min_x / self::CELL); $gx <= (int) floor($max_x / self::CELL); $gx++)
            {
                for ($gy = (int) floor($min_y / self::CELL); $gy <= (int) floor($max_y / self::CELL); $gy++)
                {
                    $this->grid[$gx . ',' . $gy][] = $n;
                }
            }
        }
    }

    /**
     * The keys of every locality containing a point -- none outside Virginia,
     * one for most points, two where a town lies within a county.
     */
    function locate($longitude, $latitude)
    {
        $found = array();
        $cell = ((int) floor($longitude / self::CELL)) . ',' . ((int) floor($latitude / self::CELL));

        foreach ($this->grid[$cell] ?? array() as $n)
        {
            if ($this->contains($n, $longitude, $latitude))
            {
                $found[] = $n;
            }
        }

        return $found;
    }

    /**
     * Locality $n's bounding box, as array(west, south, east, north).
     */
    function bbox($n)
    {
        return $this->features[$n]['bbox'];
    }

    /**
     * Whether a point is inside locality $n: inside one of its polygons, and not
     * in that polygon's holes.
     */
    function contains($n, $x, $y)
    {
        $feature = $this->features[$n];

        if ($x < $feature['bbox'][0] || $x > $feature['bbox'][2]
            || $y < $feature['bbox'][1] || $y > $feature['bbox'][3])
        {
            return FALSE;
        }

        foreach ($feature['polygons'] as $polygon)
        {
            if (!self::in_ring($x, $y, $polygon[0]))
            {
                continue;
            }

            for ($h = 1; $h < count($polygon); $h++)
            {
                if (self::in_ring($x, $y, $polygon[$h]))
                {
                    continue 2;
                }
            }

            return TRUE;
        }

        return FALSE;
    }

    /**
     * Prepare a ring for repeated point-in-polygon tests.
     *
     * A ray-casting test only needs the edges that cross the point's latitude, but
     * a naive one walks all of them -- 10,000 for Fairfax County, for each of
     * several hundred thousand points. So the ring's height is cut into bands, and
     * each band lists the edges that reach into it. A test then walks a dozen
     * edges, not ten thousand.
     */
    static function prepare_ring($ring)
    {
        $count = count($ring);
        $min_y = INF;
        $max_y = -INF;

        foreach ($ring as $point)
        {
            $min_y = min($min_y, $point[1]);
            $max_y = max($max_y, $point[1]);
        }

        $band_count = max(1, intdiv($count, 4));
        $height = ($max_y - $min_y) / $band_count ?: 1;

        $bands = array_fill(0, $band_count, array());

        /*
         * Each band holds vertex indices, not edges: index $i stands for the edge
         * from the vertex before it to $i. Integer lists are a fraction of the
         * memory of a four-element array per edge.
         */
        $xs = $ys = array();

        foreach ($ring as $point)
        {
            $xs[] = $point[0];
            $ys[] = $point[1];
        }

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++)
        {
            $first = (int) floor((min($ys[$i], $ys[$j]) - $min_y) / $height);
            $last = (int) floor((max($ys[$i], $ys[$j]) - $min_y) / $height);

            for ($b = max(0, $first); $b <= min($band_count - 1, $last); $b++)
            {
                $bands[$b][] = $i;
            }
        }

        return array(
            'min_y'  => $min_y,
            'max_y'  => $max_y,
            'height' => $height,
            'xs'     => $xs,
            'ys'     => $ys,
            'bands'  => $bands,
        );
    }

    static function in_ring($x, $y, $prepared)
    {
        if ($y < $prepared['min_y'] || $y > $prepared['max_y'])
        {
            return FALSE;
        }

        $band = min(count($prepared['bands']) - 1, (int) floor(($y - $prepared['min_y']) / $prepared['height']));

        $inside = FALSE;

        $xs = $prepared['xs'];
        $ys = $prepared['ys'];
        $last = count($xs) - 1;

        foreach ($prepared['bands'][$band] as $i)
        {
            $j = $i === 0 ? $last : $i - 1;

            if ((($ys[$i] > $y) !== ($ys[$j] > $y))
                && ($x < ($xs[$j] - $xs[$i]) * ($y - $ys[$i]) / ($ys[$j] - $ys[$i]) + $xs[$i]))
            {
                $inside = !$inside;
            }
        }

        return $inside;
    }

}
