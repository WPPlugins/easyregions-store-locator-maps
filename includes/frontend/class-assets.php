<?php
/**
 * Registers the map's script and stylesheet, and enqueues them only on
 * pages that show a map.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Assets {

    /**
     * The script and stylesheet handle.
     *
     * @since 1.0.0
     * @var   string
     */
    const HANDLE = 'wpsl-region-map';

    /**
     * The booted engine.
     *
     * @since 1.0.0
     * @var   Plugin
     */
    private $plugin;

    /**
     * Whether the colors were added to the stylesheet in this request.
     *
     * @since 1.0.0
     * @var   bool
     */
    private $colored = false;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param Plugin $plugin The booted engine.
     */
    public function __construct( Plugin $plugin ) {
        $this->plugin = $plugin;
    }

    /**
     * Register the hooks.
     *
     * @since  1.0.0
     * @return void
     */
    public function register() {
        // Before the block registers on init 10: its block.json names the stylesheet.
        add_action( 'init',                        [ $this, 'register_assets' ], 5 );
        add_action( 'wp_enqueue_scripts',          [ $this, 'enqueue_early' ] );
        add_action( 'enqueue_block_editor_assets', [ $this, 'color' ] );
        add_filter( 'wpsl_exclude_js',             [ $this, 'exclude_js' ] );
    }

    /**
     * Enqueue the assets before the head is printed when the page's content
     * has a map. A map rendered later still enqueues them itself, but
     * WordPress then moves its stylesheet to the head at the very end, and a
     * plugin that ends WordPress's output buffer early loses it.
     *
     * @since  1.0.0
     * @return void
     */
    public function enqueue_early() {
        if ( $this->needs_assets() ) {
            $this->enqueue();
        }
    }

    /**
     * Whether the queried post's content has the shortcode or the block.
     *
     * @since  1.0.0
     * @return bool
     */
    public function needs_assets() {
        $object = get_queried_object();
        $needed = false;

        if ( $object instanceof \WP_Post && '' !== $object->post_content ) {
            $needed = has_shortcode( $object->post_content, Shortcode::TAG ) || has_block( 'wpsl/region-map', $object );
        }

        /**
         * Filters whether this request needs the map's assets in the head.
         *
         * Only the queried post's content is checked, so a theme template,
         * page builder or widget that prints a map can say so here.
         *
         * @since 1.0.0
         * @param bool        $needed Whether the assets are needed.
         * @param object|null $object The queried object.
         */
        return (bool) apply_filters( 'wpsl_region_maps_needs_assets', $needed, $object );
    }

    /**
     * Register the script and the stylesheet.
     *
     * @since  1.0.0
     * @return void
     */
    public function register_assets() {
        wp_register_script( self::HANDLE, $this->plugin->url() . 'assets/js/region-map.js', [], Plugin::VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
        wp_add_inline_script( self::HANDLE, 'window.wpslRegionMap = ' . wp_json_encode( [ 'rest' => esc_url_raw( rest_url( Rest_Controller::ROUTE_NAMESPACE . '/view' ) ) ] ) . ';', 'before' );
        wp_register_style( self::HANDLE, $this->plugin->url() . 'assets/css/region-map.css', [], Plugin::VERSION );
    }

    /**
     * Enqueue the script and the stylesheet, with the colors from the
     * settings. Call while rendering a map.
     *
     * @since  1.0.0
     * @return void
     */
    public function enqueue() {
        if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
            $this->register_assets();
        }

        wp_enqueue_script( self::HANDLE );
        wp_enqueue_style( self::HANDLE );
        $this->color();
    }

    /**
     * Add the colors from the settings to the stylesheet, once per request.
     *
     * @since  1.0.0
     * @return void
     */
    public function color() {
        if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
            $this->register_assets();
        }

        if ( ! $this->colored ) {
            wp_add_inline_style( self::HANDLE, $this->custom_properties() );
            $this->colored = true;
        }
    }

    /**
     * WP Store Locator's icon font, for the icons in the detailed store
     * cards: the glyphs its own results use, picked under Appearance >
     * Icons. WP Store Locator only loads it on pages with [wpsl], under the
     * same handle, so a page with both loads it once.
     *
     * @since  1.0.0
     * @return void
     */
    public function enqueue_icon_font() {
        if ( wp_style_is( 'wpsl-fontello', 'registered' ) ) {
            wp_enqueue_style( 'wpsl-fontello' );
            return;
        }

        if ( ! defined( 'WPSL_URL' ) ) {
            return;
        }

        $debug = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG;

        wp_enqueue_style( 'wpsl-fontello', WPSL_URL . ( $debug ? 'assets/src/frontend/css/fontello.css' : 'assets/dist/frontend/css/fontello.min.css' ), [], defined( 'WPSL_VERSION_NUM' ) ? WPSL_VERSION_NUM : Plugin::VERSION );
    }

    /**
     * The colors from the settings as CSS custom properties. Themes can
     * override them: the selector has no specificity.
     *
     * @since  1.0.0
     * @return string CSS.
     */
    public function custom_properties() {
        $settings = $this->plugin->settings()->get();
        $css      = ':where(.wpsl-region-map){';

        foreach ( self::shades( $settings['base_color'] ) as $i => $color ) {
            $css .= '--wpsl-region-' . ( $i + 1 ) . ':' . $color . ';';
        }

        return $css . '--wpsl-region-empty:' . $settings['empty_color'] . ';--wpsl-region-active:' . $settings['active_color'] . ';--wpsl-region-active-border:' . $settings['active_border_color'] . ';--wpsl-region-active-border-width:' . (int) $settings['active_border_width'] . 'px;--wpsl-region-map-height:' . (int) $settings['map_height'] . 'px;}';
    }

    /**
     * Five shades of a color, from light to the color itself.
     *
     * @since  1.0.0
     * @param  string $hex A hex color, #rgb or #rrggbb.
     * @return string[] Five #rrggbb colors.
     */
    public static function shades( $hex ) {
        $hex = ltrim( (string) sanitize_hex_color( $hex ), '#' );

        if ( 3 === strlen( $hex ) ) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        if ( 6 !== strlen( $hex ) ) {
            $hex = '2271b1';
        }

        $rgb    = array_map( 'hexdec', str_split( $hex, 2 ) );
        $shades = [];

        foreach ( [ 0.2, 0.4, 0.6, 0.8, 1 ] as $strength ) {
            $color = '#';

            foreach ( $rgb as $channel ) {
                $color .= sprintf( '%02x', (int) round( 255 - ( 255 - $channel ) * $strength ) );
            }

            $shades[] = $color;
        }

        return $shades;
    }

    /**
     * Keep optimization plugins from delaying or combining the map script,
     * through WP Store Locator's exclude list.
     *
     * @since  1.0.0
     * @param  array $exclude_list Script handles and paths.
     * @return array
     */
    public function exclude_js( $exclude_list ) {
        $exclude_list   = (array) $exclude_list;
        $exclude_list[] = self::HANDLE;

        return $exclude_list;
    }
}
