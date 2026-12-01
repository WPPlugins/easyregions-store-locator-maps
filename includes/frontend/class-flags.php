<?php
/**
 * Round country SVG flags from circle-flags (MIT); sub-national regions
 * omit flags since coverage is incomplete.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Flags {

    /**
     * The folder of the flags, in the plugin.
     *
     * @since 1.0.0
     * @var   string
     */
    const PATH = 'assets/flags/';

    /**
     * The URL of a country's flag.
     *
     * @since  1.0.0
     * @param  string $country A country code, e.g. 'DE'.
     * @return string The URL, or '' when there is no flag for it.
     */
    public static function url( $country ) {
        static $available = null;

        if ( null === $available ) {
            $available = [];

            foreach ( (array) glob( Plugin::instance()->dir() . self::PATH . '*.svg' ) as $file ) {
                $available[ strtoupper( basename( $file, '.svg' ) ) ] = true;
            }
        }

        $country = strtoupper( (string) $country );

        if ( ! preg_match( '/^[A-Z]{2}$/', $country ) || ! isset( $available[ $country ] ) ) {
            return '';
        }

        return Plugin::instance()->url() . self::PATH . strtolower( $country ) . '.svg';
    }
}
