<?php
/**
 * Calculates and caches label positions and available space for region store counts.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Labels {

    /**
     * The transient the points of one view are kept in, before its key.
     *
     * @since 1.0.0
     * @var   string
     */
    const TRANSIENT = 'wpsl_region_labels_';

    /**
     * How long the points of a view are kept. The key holds the data
     * version, so new map data never reads old points.
     *
     * @since 1.0.0
     * @var   int
     */
    const TTL = MONTH_IN_SECONDS;

    /**
     * The label size, as a share of the map's longer side.
     *
     * @since 1.0.0
     * @var   float
     */
    const FONT_SHARE = 0.026;

    /**
     * The smallest a label gets in a small state, as a share of the map's
     * label size.
     *
     * @since 1.0.0
     * @var   float
     */
    const MIN_SCALE = 0.7;

    /**
     * The label points of some regions in a view. Each is worked out once
     * per data version and added to the view's kept points; a region that
     * has no point ( no area ) is kept as false, so it is not tried again.
     *
     * @since  1.0.0
     * @param  string   $key     The view: 'world', a group or a country code.
     * @param  array    $regions The view's regions: [ 'id', 'd' ].
     * @param  string   $version The map data version.
     * @param  string[] $ids     The regions that need a point: those with stores.
     * @return array Region ID => [ x, y, room ], room being the distance to the region's edge.
     */
    public static function points( $key, $regions, $version, $ids ) {
        $transient = self::TRANSIENT . md5( $key . '|' . $version . '|' . Plugin::VERSION );
        $points    = get_transient( $transient );
        $points    = is_array( $points ) ? $points : [];
        $missing   = array_flip( array_diff( array_map( 'strval', $ids ), array_keys( $points ) ) );

        if ( $missing ) {
            foreach ( $regions as $region ) {
                if ( isset( $region['id'], $region['d'], $missing[ (string) $region['id'] ] ) && is_string( $region['d'] ) ) {
                    $point = self::point( $region['d'] );

                    $points[ (string) $region['id'] ] = $point ? $point : false;
                }
            }

            // A region with stores that this view doesn't draw ( the Canary Islands on Spain's map ) has no
            // point either: kept as false too, or it would be looked for, and the points saved, on every view.
            foreach ( array_keys( $missing ) as $id ) {
                if ( ! isset( $points[ $id ] ) ) {
                    $points[ $id ] = false;
                }
            }

            set_transient( $transient, $points, self::TTL );
        }

        return array_filter( $points );
    }

    /**
     * The label size for a view, in its own units: a share of its longer
     * side, so a label is about as large on every map.
     *
     * @since  1.0.0
     * @param  string $view_box The view's viewBox.
     * @return float
     */
    public static function font_size( $view_box ) {
        $box = array_map( 'floatval', preg_split( '/[\s,]+/', trim( (string) $view_box ) ) );

        return 4 === count( $box ) ? round( max( $box[2], $box[3] ) * self::FONT_SHARE, 1 ) : 0.0;
    }

    /**
     * Determines which labels to display and calculates their sizes without overlapping.
     *
     * @since  1.0.0
     * @param  array $labels Region ID => [ x, y, room, text, count ].
     * @param  float $font   The map's label size, from font_size().
     * @param  bool  $shrink Whether a label that does not fit shows smaller.
     * @return array Region ID => [ x, y, size, text ], in the order they were placed.
     */
    public static function place( $labels, $font, $shrink = false ) {
        if ( $font <= 0 ) {
            return [];
        }

        $order = [];

        foreach ( $labels as $id => $label ) {
            list( $x, $y, $room, $text ) = $label;

            // The room a number needs around its point: its digits, and a margin.
            $text  = (string) $text;
            $scale = $room / ( $font * ( 0.42 + 0.22 * strlen( $text ) ) );

            if ( $scale < 1 && ! $shrink ) {
                continue;
            }

            $order[] = [
                'id'    => (string) $id,
                'x'     => (float) $x,
                'y'     => (float) $y,
                'room'  => (float) $room,
                'text'  => $text,
                'count' => isset( $label[4] ) ? (int) $label[4] : 0,
                'fits'  => $scale >= 1,
                'size'  => round( $font * max( self::MIN_SCALE, min( 1, $scale ) ), 1 ),
            ];
        }

        usort( $order, function ( $a, $b ) {
            if ( $a['fits'] !== $b['fits'] ) {
                return $a['fits'] ? -1 : 1;
            }

            $first = $a['fits'] ? $b['room'] <=> $a['room'] : $b['count'] <=> $a['count'];

            return $first ?: strcmp( $a['id'], $b['id'] );
        } );

        $placed = [];
        $boxes  = [];

        foreach ( $order as $label ) {
            // The text and its halo: about 0.6em per digit, 1.2em high.
            $box = [ $label['x'], $label['y'], $label['size'] * ( 0.3 * strlen( $label['text'] ) + 0.15 ), $label['size'] * 0.6 ];

            foreach ( $boxes as $other ) {
                if ( abs( $box[0] - $other[0] ) < $box[2] + $other[2] && abs( $box[1] - $other[1] ) < $box[3] + $other[3] ) {
                    continue 2;
                }
            }

            $boxes[]                = $box;
            $placed[ $label['id'] ] = [ $label['x'], $label['y'], $label['size'], $label['text'] ];
        }

        return $placed;
    }

    /**
     * The label point of one path: the point in its largest piece of land
     * furthest from that piece's edge.
     *
     * @since  1.0.0
     * @param  string $d A path of absolute M, L and Z commands.
     * @return array|null [ x, y, room ], or null when the path has no piece with an area.
     */
    public static function point( $d ) {
        $largest = null;
        $area    = 0.0;

        foreach ( preg_split( '/(?=M)/', $d, -1, PREG_SPLIT_NO_EMPTY ) as $piece ) {
            if ( ! preg_match_all( '/(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $piece, $m ) || count( $m[1] ) < 3 ) {
                continue;
            }

            $ring = [];

            foreach ( $m[1] as $i => $x ) {
                $ring[] = [ (float) $x, (float) $m[2][ $i ] ];
            }

            $size = self::area( $ring );

            if ( $size > $area ) {
                $area    = $size;
                $largest = $ring;
            }
        }

        return $largest ? self::polylabel( $largest ) : null;
    }

    /**
     * The area of a ring.
     *
     * @since  1.0.0
     * @param  array $ring [ [ x, y ], ... ].
     * @return float
     */
    private static function area( $ring ) {
        $sum = 0.0;
        $n   = count( $ring );

        for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
            $sum += $ring[ $i ][0] * $ring[ $j ][1] - $ring[ $j ][0] * $ring[ $i ][1];
        }

        return abs( $sum ) / 2;
    }

    /**
     * The point inside a ring furthest from its edge: Mapbox's polylabel,
     * which searches cells of the bounding box from the most promising down
     * until no cell can beat the best point by more than the precision.
     *
     * A PHP port of polylabel ( https://github.com/mapbox/polylabel ), which is
     * under the ISC License:
     *
     * Copyright (c) 2016 Mapbox
     *
     * Permission to use, copy, modify, and/or distribute this software for any
     * purpose with or without fee is hereby granted, provided that the above
     * copyright notice and this permission notice appear in all copies.
     *
     * THE SOFTWARE IS PROVIDED "AS IS" AND ISC DISCLAIMS ALL WARRANTIES WITH
     * REGARD TO THIS SOFTWARE INCLUDING ALL IMPLIED WARRANTIES OF
     * MERCHANTABILITY AND FITNESS. IN NO EVENT SHALL ISC BE LIABLE FOR ANY
     * SPECIAL, DIRECT, INDIRECT, OR CONSEQUENTIAL DAMAGES OR ANY DAMAGES
     * WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS, WHETHER IN AN
     * ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION, ARISING OUT OF
     * OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THIS SOFTWARE.
     *
     * @since  1.0.0
     * @param  array $ring [ [ x, y ], ... ].
     * @return array [ x, y, room ].
     */
    private static function polylabel( $ring ) {
        $xs   = array_column( $ring, 0 );
        $ys   = array_column( $ring, 1 );
        $minx = min( $xs );
        $miny = min( $ys );
        $maxx = max( $xs );
        $maxy = max( $ys );
        $size = min( $maxx - $minx, $maxy - $miny );

        if ( $size <= 0 ) {
            return [ round( $minx, 1 ), round( $miny, 1 ), 0.0 ];
        }

        $precision = max( 1, $size / 100 );
        $queue     = new \SplPriorityQueue();
        $half      = $size / 2;

        for ( $x = $minx; $x < $maxx; $x += $size ) {
            for ( $y = $miny; $y < $maxy; $y += $size ) {
                self::push( $queue, $x + $half, $y + $half, $half, $ring );
            }
        }

        // The centroid of the points is a good first guess.
        $cx   = array_sum( $xs ) / count( $xs );
        $cy   = array_sum( $ys ) / count( $ys );
        $best = [ $cx, $cy, self::distance( $cx, $cy, $ring ) ];

        while ( ! $queue->isEmpty() ) {
            list( $x, $y, $h, $d ) = $queue->extract();

            if ( $d > $best[2] ) {
                $best = [ $x, $y, $d ];
            }

            if ( $d + $h * M_SQRT2 - $best[2] <= $precision ) {
                continue;
            }

            $h /= 2;
            self::push( $queue, $x - $h, $y - $h, $h, $ring );
            self::push( $queue, $x + $h, $y - $h, $h, $ring );
            self::push( $queue, $x - $h, $y + $h, $h, $ring );
            self::push( $queue, $x + $h, $y + $h, $h, $ring );
        }

        return [ round( $best[0], 1 ), round( $best[1], 1 ), round( max( 0, $best[2] ), 1 ) ];
    }

    /**
     * Queue a cell by the best distance any point in it could have.
     *
     * @since  1.0.0
     * @param  \SplPriorityQueue $queue The cells.
     * @param  float             $x     The cell's centre.
     * @param  float             $y     The cell's centre.
     * @param  float             $h     Half the cell's side.
     * @param  array             $ring  The ring.
     * @return void
     */
    private static function push( $queue, $x, $y, $h, $ring ) {
        $d = self::distance( $x, $y, $ring );
        $queue->insert( [ $x, $y, $h, $d ], $d + $h * M_SQRT2 );
    }

    /**
     * The distance from a point to a ring's edge: positive inside, negative outside.
     *
     * @since  1.0.0
     * @param  float $px   The point.
     * @param  float $py   The point.
     * @param  array $ring [ [ x, y ], ... ].
     * @return float
     */
    private static function distance( $px, $py, $ring ) {
        $inside = false;
        $best   = INF;
        $n      = count( $ring );

        for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
            list( $ax, $ay ) = $ring[ $i ];
            list( $bx, $by ) = $ring[ $j ];

            if ( ( $ay > $py ) !== ( $by > $py ) && $px < ( $bx - $ax ) * ( $py - $ay ) / ( $by - $ay ) + $ax ) {
                $inside = ! $inside;
            }

            $dx = $bx - $ax;
            $dy = $by - $ay;
            $x  = $ax;
            $y  = $ay;

            if ( $dx || $dy ) {
                $t = ( ( $px - $ax ) * $dx + ( $py - $ay ) * $dy ) / ( $dx * $dx + $dy * $dy );

                if ( $t > 1 ) {
                    $x = $bx;
                    $y = $by;
                } elseif ( $t > 0 ) {
                    $x = $ax + $dx * $t;
                    $y = $ay + $dy * $t;
                }
            }

            $best = min( $best, ( $px - $x ) ** 2 + ( $py - $y ) ** 2 );
        }

        return ( $inside ? 1 : -1 ) * sqrt( $best );
    }
}
