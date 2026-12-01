<?php
/**
 * Decodes the rings in the lookup files.
 *
 * Each ring is an encoded polyline (Google's algorithm, precision 5, points
 * as latitude then longitude), the same as region-packs writes them.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Polyline {

    /**
     * Decode one ring.
     *
     * @since  1.0.0
     * @param  string $text The encoded ring.
     * @return array  [ [ lng, lat ], ... ]
     */
    public static function decode_ring( $text ) {
        $ring   = [];
        $index  = 0;
        $length = strlen( $text );
        $lat    = 0;
        $lng    = 0;

        while ( $index < $length ) {
            $lat   += self::next_value( $text, $index, $length );
            $lng   += self::next_value( $text, $index, $length );
            $ring[] = [ $lng / 1e5, $lat / 1e5 ];
        }

        return $ring;
    }

    /**
     * Decode a lookup entry's polygons: a list of polygons, each a list of
     * encoded rings (outer ring first, then holes).
     *
     * @since  1.0.0
     * @param  array $polygons [ [ 'ring', ... ], ... ]
     * @return array [ [ [ [ lng, lat ], ... ], ... ], ... ]
     */
    public static function decode_polygons( $polygons ) {
        $decoded = [];

        foreach ( (array) $polygons as $polygon ) {
            $rings = [];

            foreach ( (array) $polygon as $ring ) {
                $rings[] = self::decode_ring( (string) $ring );
            }

            $decoded[] = $rings;
        }

        return $decoded;
    }

    /**
     * Read one signed value and move $index past it. A value cut off at the
     * end of the text counts as 0.
     *
     * @since  1.0.0
     * @param  string $text   The encoded ring.
     * @param  int    $index  Read position, moved forward.
     * @param  int    $length Length of $text.
     * @return int
     */
    private static function next_value( $text, &$index, $length ) {
        $result = 0;
        $shift  = 0;

        do {
            if ( $index >= $length ) {
                return 0;
            }

            $byte    = ord( $text[ $index++ ] ) - 63;
            $result |= ( $byte & 0x1f ) << $shift;
            $shift  += 5;
        } while ( $byte >= 0x20 );

        return ( $result & 1 ) ? ~( $result >> 1 ) : ( $result >> 1 );
    }
}