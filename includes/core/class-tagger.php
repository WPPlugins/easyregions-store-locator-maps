<?php
/**
 * Turns a store's coordinates into its region IDs: country, state (admin1)
 * and county (admin2) where the map data has counties.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Tagger {

    /**
     * How far outside every region a point may lie and still get the nearest
     * one: a pier, or a small island lost in simplification.
     *
     * @since 1.0.0
     * @var   float
     */
    const FALLBACK_KM = 5;

    /**
     * How many regions' decoded polygons are kept; the oldest go first. Keeps
     * the memory of a batch across many countries in check.
     *
     * @since 1.0.0
     * @var   int
     */
    const MAX_DECODED = 25;

    /**
     * Loads the lookup files.
     *
     * @since 1.0.0
     * @var   Pack_Store
     */
    private $packs;

    /**
     * Decoded polygons by region ID, so a big outline is decoded once, not
     * for every store (at most MAX_DECODED regions). Country and state IDs never collide ("US", "US-CA").
     *
     * @since 1.0.0
     * @var   array
     */
    private $decoded = [];

    /**
     * Whether the last tag() could read every map data file it needed.
     *
     * @since 1.0.0
     * @var   bool
     */
    private $complete = true;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param Pack_Store $packs Loads the lookup files.
     */
    public function __construct( Pack_Store $packs ) {
        $this->packs = $packs;
    }

    /**
     * Whether the last tag() could read every map data file it needed. When
     * not, its answer says nothing about the point: a '' may only mean a
     * missing file.
     *
     * @since  1.0.0
     * @return bool
     */
    public function complete() {
        return $this->complete;
    }

    /**
     * The region IDs for a point.
     *
     * The country comes from the world lookup, else the nearest country within
     * FALLBACK_KM, else $country_iso when it names a known country. The state
     * comes from that country's lookup the same way. Each ID is '' when no
     * region matches.
     *
     * @since  1.0.0
     * @param  float  $lat         Latitude.
     * @param  float  $lng         Longitude.
     * @param  string $country_iso WP Store Locator's wpsl_country_iso, e.g. "nl", or ''.
     * @return array  [ 'country' => 'NL', 'admin1' => 'NL-UT', 'admin2' => '' ]
     */
    public function tag( $lat, $lng, $country_iso = '' ) {
        $tags           = [ 'country' => '', 'admin1' => '', 'admin2' => '' ];
        $this->complete = true;

        if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || abs( (float) $lat ) > 90 || abs( (float) $lng ) > 180 ) {
            return $tags;
        }

        $lat   = (float) $lat;
        $lng   = (float) $lng;
        $world = $this->packs->get( 'world', 'lookup' );

        if ( ! $world || ! isset( $world['country'] ) ) {
            $this->complete = false;
        }

        if ( $world && isset( $world['country'] ) ) {
            $tags['country'] = $this->find( $world['country'], $lng, $lat );

            if ( '' === $tags['country'] && '' !== (string) $country_iso ) {
                $iso = strtoupper( (string) $country_iso );

                foreach ( $world['country'] as $country ) {
                    if ( $country['id'] === $iso ) {
                        $tags['country'] = $iso;
                        break;
                    }
                }
            }
        }

        if ( '' !== $tags['country'] ) {
            $states = $this->packs->get( $tags['country'], 'lookup' );

            if ( $states && isset( $states['admin1'] ) ) {
                $tags['admin1'] = $this->find( $states['admin1'], $lng, $lat );
            } elseif ( $this->packs->expects( $tags['country'], 'lookup' ) ) {
                // The country has states, but their file can't be read.
                $this->complete = false;
            }
        }

        /**
         * Filters a point's region IDs.
         *
         * WP Store Locator Pro finds the county here and takes the state from
         * the county's parent, so the two never disagree.
         *
         * @since 1.0.0
         * @param array  $tags   [ 'country' => ..., 'admin1' => ..., 'admin2' => ... ]
         * @param float  $lat    Latitude.
         * @param float  $lng    Longitude.
         * @param Tagger $tagger This tagger, for its find() method.
         */
        $tags = apply_filters( 'wpsl_region_maps_tag', $tags, $lat, $lng, $this );

        return [
            'country' => isset( $tags['country'] ) ? (string) $tags['country'] : '',
            'admin1'  => isset( $tags['admin1'] ) ? (string) $tags['admin1'] : '',
            'admin2'  => isset( $tags['admin2'] ) ? (string) $tags['admin2'] : '',
        ];
    }

    /**
     * The region that holds the point, else the nearest one within
     * FALLBACK_KM, else ''.
     *
     * When several regions hold the point, the one with the smallest bounding
     * box wins: an enclave such as the Vatican lies inside Italy's simplified
     * outline too.
     *
     * @since  1.0.0
     * @param  array $regions A lookup list: [ [ 'id' => ..., 'bbox' => [...], 'polygons' => [...] ], ... ]
     * @param  float $lng     Longitude.
     * @param  float $lat     Latitude.
     * @return string The region ID, or ''.
     */
    public function find( $regions, $lng, $lat ) {
        $found = '';
        $area  = INF;

        foreach ( $regions as $region ) {
            $box      = $region['bbox'];
            $box_area = ( $box[2] - $box[0] ) * ( $box[3] - $box[1] );

            if ( $box_area < $area && Geometry::bbox_contains( $box, $lng, $lat ) && Geometry::point_in_polygons( $lng, $lat, $this->polygons( $region ) ) ) {
                $found = (string) $region['id'];
                $area  = $box_area;
            }
        }

        if ( '' !== $found ) {
            return $found;
        }

        $nearest  = '';
        $distance = self::FALLBACK_KM;

        foreach ( $regions as $region ) {
            if ( ! Geometry::bbox_near( $region['bbox'], $lng, $lat, self::FALLBACK_KM ) ) {
                continue;
            }

            $km = Geometry::distance_km( $lng, $lat, $this->polygons( $region ) );

            if ( $km <= $distance ) {
                $nearest  = (string) $region['id'];
                $distance = $km;
            }
        }

        return $nearest;
    }

    /**
     * A region's decoded polygons, decoded the first time they are needed.
     *
     * @since  1.0.0
     * @param  array $region A lookup entry: [ 'id' => ..., 'polygons' => [...] ]
     * @return array
     */
    private function polygons( $region ) {
        $id = (string) $region['id'];

        if ( ! isset( $this->decoded[ $id ] ) ) {
            if ( count( $this->decoded ) >= self::MAX_DECODED ) {
                array_shift( $this->decoded );
            }

            $this->decoded[ $id ] = Polyline::decode_polygons( $region['polygons'] );
        }

        return $this->decoded[ $id ];
    }
}
