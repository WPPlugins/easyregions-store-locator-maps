<?php
/**
 * The one attribute whitelist the shortcode, the block and the REST endpoint
 * share: region, category, empty, template, icons, shading, labels, flags and height.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Attributes {

    /**
     * A region ID: a country (US), a state (US-CA) or a county (US-CA~06037).
     *
     * @since 1.0.0
     * @var   string
     */
    const REGION_PATTERN = '/^[A-Z]{2}(-[A-Z0-9]{1,3})?(~[A-Za-z0-9_-]{1,40})?$/';

    /**
     * The most store categories one map filters on.
     *
     * @since 1.0.0
     * @var   int
     */
    const MAX_CATEGORIES = 20;

    /**
     * The longest category value read, in characters. Values come from public
     * requests too, so they are cut before they are split and sanitized.
     *
     * @since 1.0.0
     * @var   int
     */
    const MAX_CATEGORY_LENGTH = 4096;

    /**
     * Clean one region value: 'world', a group of countries ( 'europe',
     * 'eu', a continent, see Region_Groups ), a region ID with its country
     * and state part upper-cased, or '' when it is none of these.
     *
     * @since  1.0.0
     * @param  mixed $value The submitted value.
     * @return string
     */
    public static function region_id( $value ) {
        if ( ! is_string( $value ) ) {
            return '';
        }

        $value = trim( $value );

        if ( 'world' === strtolower( $value ) ) {
            return 'world';
        }

        // Before the country check: "eu" would pass as a country code.
        if ( Region_Groups::is_group( strtolower( $value ) ) ) {
            return strtolower( $value );
        }

        $parts    = explode( '~', $value, 2 );
        $parts[0] = strtoupper( $parts[0] );
        $value    = implode( '~', $parts );

        return preg_match( self::REGION_PATTERN, $value ) ? $value : '';
    }

    /**
     * Clean the height value: a map height in pixels within the Maximum
     * height of the map setting's range, or 0 for that setting.
     *
     * @since  1.0.0
     * @param  mixed $value The submitted value.
     * @return int
     */
    public static function height( $value ) {
        $value = is_int( $value ) ? (string) $value : ( is_string( $value ) ? trim( preg_replace( '/px$/i', '', trim( $value ) ) ) : '' );

        if ( ! preg_match( '/^\d{1,5}$/', $value ) ) {
            return 0;
        }

        return (int) $value >= Settings::MAP_HEIGHTS[0] && (int) $value <= Settings::MAP_HEIGHTS[1] ? (int) $value : 0;
    }

    /**
     * Clean the icons value: 'true' or 'false' when it says so, otherwise
     * 'auto', which follows "Use icons?" in WP Store Locator's Appearance
     * settings.
     *
     * @since  1.0.0
     * @param  mixed $value The submitted value.
     * @return string 'auto', 'true' or 'false'.
     */
    public static function icons( $value ) {
        if ( is_bool( $value ) ) {
            return $value ? 'true' : 'false';
        }

        $value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';

        if ( in_array( $value, [ 'true', '1', 'yes', 'on' ], true ) ) {
            return 'true';
        }

        return in_array( $value, [ 'false', '0', 'no', 'off' ], true ) ? 'false' : 'auto';
    }

    /**
     * Clean submitted attributes: known keys only, valid values only, the
     * default for anything else.
     *
     * @since  1.0.0
     * @param  mixed $input    Submitted attributes.
     * @param  array $defaults The site's settings, see Settings::get(): what 'empty', 'shading',
     *                         'labels' and 'flags' are without the attribute. Settings::defaults() when left out.
     * @return array {
     *     @type string   $region   'auto', 'world', a group or a region ID.
     *     @type string[] $category Store category slugs, sorted; empty for all stores.
     *     @type string   $empty    'show' or 'hide'.
     *     @type string   $template 'detailed' ( cards with contact details and buttons ) or 'simple'.
     *     @type string   $icons    'auto', 'true' or 'false', see icons().
     *     @type string   $shading  'steps' ( five shades ) or 'gradient' ( a shade per count ).
     *     @type string   $labels   'show' ( each region's store count on the map ) or 'hide'.
     *     @type string   $flags    'show' ( country flags in the lists, the breadcrumb and the heading ) or 'hide'.
     *     @type int      $height   The map's maximum height in pixels, 0 for the site's setting.
     * }
     */
    public static function sanitize( $input, $defaults = [] ) {
        $input    = is_array( $input ) ? $input : [];
        $defaults = Settings::sanitize( is_array( $defaults ) ? $defaults : [] );
        $region = isset( $input['region'] ) ? self::region_id( $input['region'] ) : '';

        $categories = isset( $input['category'] ) && is_string( $input['category'] ) ? explode( ',', substr( $input['category'], 0, self::MAX_CATEGORY_LENGTH ), self::MAX_CATEGORIES + 1 ) : [];
        $categories = array_values( array_unique( array_filter( array_map( 'sanitize_title', array_slice( $categories, 0, self::MAX_CATEGORIES ) ) ) ) );
        sort( $categories );

        $clean = [
            'region'   => '' === $region ? 'auto' : $region,
            'category' => array_slice( $categories, 0, self::MAX_CATEGORIES ),
            'empty'    => isset( $input['empty'] ) && in_array( $input['empty'], [ 'show', 'hide' ], true ) ? $input['empty'] : $defaults['empty'],
            'template' => isset( $input['template'] ) && 'simple' === $input['template'] ? 'simple' : 'detailed',
            'icons'    => self::icons( isset( $input['icons'] ) ? $input['icons'] : '' ),
            'shading'  => isset( $input['shading'] ) && in_array( $input['shading'], [ 'steps', 'gradient' ], true ) ? $input['shading'] : $defaults['shading'],
            'labels'   => isset( $input['labels'] ) && in_array( $input['labels'], [ 'show', 'hide' ], true ) ? $input['labels'] : $defaults['labels'],
            'flags'    => isset( $input['flags'] ) && in_array( $input['flags'], [ 'show', 'hide' ], true ) ? $input['flags'] : $defaults['flags'],
            'height'   => self::height( isset( $input['height'] ) ? $input['height'] : '' ),
        ];

        /**
         * Filters a map's cleaned attributes. WP Store Locator Pro adds its own.
         *
         * @since 1.0.0
         * @param array $clean The cleaned attributes.
         * @param array $input The submitted attributes.
         */
        return (array) apply_filters( 'wpsl_region_maps_attributes', $clean, $input );
    }

    /**
     * The attributes as a shortcode or REST request writes them.
     *
     * @since  1.0.0
     * @param  array $atts Cleaned attributes.
     * @return array 'region', 'category', 'empty', 'template', 'icons', 'shading', 'labels' and 'flags' as strings.
     */
    public static function to_strings( $atts ) {
        return [
            'region'   => (string) $atts['region'],
            'category' => implode( ',', (array) $atts['category'] ),
            'empty'    => (string) $atts['empty'],
            'template' => isset( $atts['template'] ) ? (string) $atts['template'] : 'detailed',
            'icons'    => isset( $atts['icons'] ) ? (string) $atts['icons'] : 'auto',
            'shading'  => isset( $atts['shading'] ) ? (string) $atts['shading'] : 'steps',
            'labels'   => isset( $atts['labels'] ) ? (string) $atts['labels'] : 'show',
            'flags'    => isset( $atts['flags'] ) ? (string) $atts['flags'] : 'show',
        ];
    }
}
