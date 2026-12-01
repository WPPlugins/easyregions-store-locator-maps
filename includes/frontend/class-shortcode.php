<?php
/**
 * The [wpsl_region_map] shortcode, a thin layer over the renderer.
 *
 * The block renders through it as well.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Shortcode {

    /**
     * The shortcode tag.
     *
     * @since 1.0.0
     * @var   string
     */
    const TAG = 'wpsl_region_map';

    /**
     * The booted engine.
     *
     * @since 1.0.0
     * @var   Plugin
     */
    private $plugin;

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
     * Register the shortcode.
     *
     * @since  1.0.0
     * @return void
     */
    public function register() {
        add_shortcode( self::TAG, [ $this, 'render' ] );
    }

    /**
     * Render a map at the region the page's query arguments ask for.
     *
     * @since  1.0.0
     * @param  array|string $atts The shortcode attributes ('' when there are none).
     * @return string HTML.
     */
    public function render( $atts ) {
        $atts     = Attributes::sanitize( is_array( $atts ) ? $atts : [], $this->plugin->settings()->get() );
        $renderer = $this->plugin->renderer();

        // The categories of a map on a page are the site's own choice: their counts may be kept.
        $this->plugin->counts()->trust( $atts['category'] );
        $instance = $renderer->next_instance();
        $param    = Renderer::param( $instance );
        $page_arg = Renderer::page_param( $instance );

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public, read-only map state from the URL.
        $requested = isset( $_GET[ $param ] ) && is_string( $_GET[ $param ] ) ? sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) : '';
        $page      = isset( $_GET[ $page_arg ] ) && is_string( $_GET[ $page_arg ] ) ? min( Rest_Controller::MAX_PAGE, max( 1, absint( $_GET[ $page_arg ] ) ) ) : 1;
        // phpcs:enable

        // On the region page, the first map's region comes from the path, also when the URL still has an argument for it.
        $urls = $this->plugin->region_urls();

        if ( null !== $urls->current() && $urls->applies( self::current_url(), $instance ) ) {
            $requested = $urls->current();
        }

        $this->plugin->assets()->enqueue();

        // The detailed cards' icons are glyphs of WP Store Locator's icon font. Loaded now: the panel can switch to stores later, over REST.
        if ( 'detailed' === $atts['template'] && $renderer->stores()->icon_settings( $atts['icons'] )['enabled'] ) {
            $this->plugin->assets()->enqueue_icon_font();
        }

        return $renderer->map( $atts, $instance, $requested, $page, self::current_url() );
    }

    /**
     * The URL of the current request, as a path with its query string: the
     * map's links keep every other query argument.
     *
     * @since  1.0.0
     * @return string
     */
    public static function current_url() {
        $uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

        return Rest_Controller::valid_url( $uri ) ? $uri : '/';
    }
}