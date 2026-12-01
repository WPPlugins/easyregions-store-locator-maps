<?php
/**
 * Point-in-polygon and distance maths on lookup polygons.
 *
 * Longitude and latitude are treated as x and y, like region-packs does.
 * Polygons that cross the antimeridian are already split at ±180 in the
 * lookup files, so no wrapping is needed here.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Geometry {

    /**
     * Kilometres per degree of latitude.
     *
     * @since 1.0.0
     * @var   float
     */
    const KM_PER_DEGREE = 111.195;

    /**
     * Whether [ minLng, minLat, maxLng, maxLat ] holds the point.
     *
     * @since  1.0.0
     * @param  array $bbox [ minLng, minLat, maxLng, maxLat ]
     * @param  float $lng  Longitude.
     * @param  float $lat  Latitude.
     * @return bool
     */
    public static function bbox_contains( $bbox, $lng, $lat ) {
        return $lng >= $bbox[0] && $lng <= $bbox[2] && $lat >= $bbox[1] && $lat <= $bbox[3];
    }

    /**
     * Whether the point lies within $km of the bounding box.
     *
     * @since  1.0.0
     * @param  array $bbox [ minLng, minLat, maxLng, maxLat ]
     * @param  float $lng  Longitude.
     * @param  float $lat  Latitude.
     * @param  float $km   Distance in kilometres.
     * @return bool
     */
    public static function bbox_near( $bbox, $lng, $lat, $km ) {
        $dlat = $km / self::KM_PER_DEGREE;
        $dlng = $km / ( self::KM_PER_DEGREE * max( cos( deg2rad( $lat ) ), 0.01 ) );

        return self::bbox_contains( [ $bbox[0] - $dlng, $bbox[1] - $dlat, $bbox[2] + $dlng, $bbox[3] + $dlat ], $lng, $lat );
    }

    /**
     * Even-odd ray cast against one ring.
     *
     * @since  1.0.0
     * @param  float $lng  Longitude.
     * @param  float $lat  Latitude.
     * @param  array $ring [ [ lng, lat ], ... ]
     * @return bool
     */
    public static function point_in_ring( $lng, $lat, $ring ) {
        $inside = false;
        $count  = count( $ring );

        for ( $i = 0, $j = $count - 1; $i < $count; $j = $i++ ) {
            $xi = $ring[ $i ][0];
            $yi = $ring[ $i ][1];
            $xj = $ring[ $j ][0];
            $yj = $ring[ $j ][1];

            if ( ( $yi > $lat ) !== ( $yj > $lat ) && $lng < ( $xj - $xi ) * ( $lat - $yi ) / ( $yj - $yi ) + $xi ) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /**
     * Whether the point is inside the outer ring of any polygon and in none of
     * that polygon's holes.
     *
     * @since  1.0.0
     * @param  float $lng      Longitude.
     * @param  float $lat      Latitude.
     * @param  array $polygons Decoded polygons.
     * @return bool
     */
    public static function point_in_polygons( $lng, $lat, $polygons ) {
        foreach ( $polygons as $polygon ) {
            if ( empty( $polygon ) || ! self::point_in_ring( $lng, $lat, $polygon[0] ) ) {
                continue;
            }

            $in_hole = false;

            foreach ( array_slice( $polygon, 1 ) as $hole ) {
                if ( self::point_in_ring( $lng, $lat, $hole ) ) {
                    $in_hole = true;
                    break;
                }
            }

            if ( ! $in_hole ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Distance in kilometres from the point to the nearest edge of the
     * polygons, 0 when inside. Measured on a flat projection centred on the
     * point, which is accurate over the few kilometres it is used for.
     *
     * @since  1.0.0
     * @param  float $lng      Longitude.
     * @param  float $lat      Latitude.
     * @param  array $polygons Decoded polygons.
     * @return float INF when there are no edges.
     */
    public static function distance_km( $lng, $lat, $polygons ) {
        if ( self::point_in_polygons( $lng, $lat, $polygons ) ) {
            return 0.0;
        }

        $kx   = self::KM_PER_DEGREE * cos( deg2rad( $lat ) );
        $ky   = self::KM_PER_DEGREE;
        $best = INF;

        foreach ( $polygons as $polygon ) {
            foreach ( $polygon as $ring ) {
                for ( $i = 1, $count = count( $ring ); $i < $count; $i++ ) {
                    $ax = ( $ring[ $i - 1 ][0] - $lng ) * $kx;
                    $ay = ( $ring[ $i - 1 ][1] - $lat ) * $ky;
                    $bx = ( $ring[ $i ][0] - $lng ) * $kx;
                    $by = ( $ring[ $i ][1] - $lat ) * $ky;

                    $best = min( $best, self::origin_to_segment( $ax, $ay, $bx, $by ) );
                }
            }
        }

        return $best;
    }

    /**
     * Distance from (0, 0) to the segment A-B.
     *
     * @since  1.0.0
     * @param  float $ax A's x.
     * @param  float $ay A's y.
     * @param  float $bx B's x.
     * @param  float $by B's y.
     * @return float
     */
    private static function origin_to_segment( $ax, $ay, $bx, $by ) {
        $dx   = $bx - $ax;
        $dy   = $by - $ay;
        $len2 = $dx * $dx + $dy * $dy;
        $t    = $len2 > 0 ? max( 0, min( 1, -( $ax * $dx + $ay * $dy ) / $len2 ) ) : 0;

        return hypot( $ax + $t * $dx, $ay + $t * $dy );
    }
}
