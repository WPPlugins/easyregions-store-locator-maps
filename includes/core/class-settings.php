<?php
/**
 * The region map settings, stored in one option.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Settings {

    /**
     * The option name.
     *
     * @since 1.0.0
     * @var   string
     */
    const OPTION = 'wpsl_region_maps';

    /**
     * The thinnest and thickest border of the selected region, in pixels.
     *
     * @since 1.0.0
     * @var   int[]
     */
    const BORDER_WIDTHS = [ 1, 6 ];

    /**
     * The least and the most the map's height may be capped at, in pixels.
     * A map is as wide as its column allows, as long as it stays within that
     * height: lowering the cap makes a wide map narrower too.
     *
     * @since 1.0.0
     * @var   int[]
     */
    const MAP_HEIGHTS = [ 200, 1200 ];

    /**
     * Every setting with its default.
     *
     * @since  1.0.0
     * @return array
     */
    public static function defaults() {
        return [
            'base_color'          => '#2271b1',
            'empty_color'         => '#dcdcde',
            'active_color'        => '#f0b849',
            'active_border_color' => '#a36d00',
            'active_border_width' => 1,
            'map_height'          => 600,
            'empty'               => 'show',
            'shading'             => 'steps',
            'labels'              => 'show',
            'flags'               => 'show',
            'region_pages'        => false,
            'region_page'         => 0,
        ];
    }

    /**
     * Clean submitted settings: known keys only, valid values only,
     * the default for anything else.
     *
     * @since  1.0.0
     * @param  mixed $input Submitted settings.
     * @return array
     */
    public static function sanitize( $input ) {
        $input  = is_array( $input ) ? $input : [];
        $values = self::defaults();

        foreach ( [ 'base_color', 'empty_color', 'active_color', 'active_border_color' ] as $key ) {
            $color = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? sanitize_hex_color( $input[ $key ] ) : '';

            if ( $color ) {
                $values[ $key ] = $color;
            }
        }

        // A whole number of pixels within the range; anything else keeps the default.
        if ( isset( $input['active_border_width'] ) && is_scalar( $input['active_border_width'] ) && preg_match( '/^\d+$/', (string) $input['active_border_width'] ) ) {
            $width = (int) $input['active_border_width'];

            if ( $width >= self::BORDER_WIDTHS[0] && $width <= self::BORDER_WIDTHS[1] ) {
                $values['active_border_width'] = $width;
            }
        }

        if ( isset( $input['map_height'] ) && is_scalar( $input['map_height'] ) && preg_match( '/^\d+$/', (string) $input['map_height'] ) && (int) $input['map_height'] >= self::MAP_HEIGHTS[0] && (int) $input['map_height'] <= self::MAP_HEIGHTS[1] ) {
            $values['map_height'] = (int) $input['map_height'];
        }

        if ( isset( $input['empty'] ) && in_array( $input['empty'], [ 'show', 'hide' ], true ) ) {
            $values['empty'] = $input['empty'];
        }

        if ( isset( $input['shading'] ) && in_array( $input['shading'], [ 'steps', 'gradient' ], true ) ) {
            $values['shading'] = $input['shading'];
        }

        if ( isset( $input['labels'] ) && in_array( $input['labels'], [ 'show', 'hide' ], true ) ) {
            $values['labels'] = $input['labels'];
        }

        if ( isset( $input['flags'] ) && in_array( $input['flags'], [ 'show', 'hide' ], true ) ) {
            $values['flags'] = $input['flags'];
        }

        $values['region_pages'] = ! empty( $input['region_pages'] );

        if ( isset( $input['region_page'] ) && is_scalar( $input['region_page'] ) && preg_match( '/^\d+$/', (string) $input['region_page'] ) ) {
            $values['region_page'] = (int) $input['region_page'];
        }

        return $values;
    }

    /**
     * All settings, or one.
     *
     * @since  1.0.0
     * @param  string|null $key A setting name, or null for all.
     * @return mixed
     */
    public function get( $key = null ) {
        $saved = get_option( self::OPTION, null );

        // Not saved yet: kept as an empty, autoloaded option from here on, so a
        // request without a map doesn't ask the database for an option that isn't there.
        if ( null === $saved ) {
            add_option( self::OPTION, [], '', true );
            $saved = [];
        }

        $values = self::sanitize( $saved );

        if ( null === $key ) {
            return $values;
        }

        return isset( $values[ $key ] ) ? $values[ $key ] : null;
    }

    /**
     * Save submitted settings.
     *
     * @since  1.0.0
     * @param  mixed $input Submitted settings.
     * @return void
     */
    public function save( $input ) {
        // Autoloaded: the region pages setting is read on every request.
        update_option( self::OPTION, self::sanitize( $input ), true );
        wp_set_option_autoload( self::OPTION, true );
    }
}