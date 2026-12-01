<?php
/**
 * GET /wpsl-region-maps/v1/view: the parts of a map at a region, for the
 * script to swap in place. Public and read-only.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Rest_Controller {

    /**
     * The REST namespace.
     *
     * @since 1.0.0
     * @var   string
     */
    const ROUTE_NAMESPACE = 'wpsl-region-maps/v1';

    /**
     * The furthest "Show more" page a map can ask for.
     *
     * @since 1.0.0
     * @var   int
     */
    const MAX_PAGE = 500;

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
     * Register the hooks.
     *
     * @since  1.0.0
     * @return void
     */
    public function register() {
        add_action( 'rest_api_init', [ $this, 'routes' ] );
    }

    /**
     * Register the route.
     *
     * @since  1.0.0
     * @return void
     */
    public function routes() {
        register_rest_route( self::ROUTE_NAMESPACE, '/view', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'view' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'region'   => [
                    'type'              => 'string',
                    'default'           => '',
                    'validate_callback' => [ __CLASS__, 'valid_region' ],
                ],
                'start'    => [
                    'type'              => 'string',
                    'default'           => 'auto',
                    'validate_callback' => [ __CLASS__, 'valid_start' ],
                ],
                'category' => [
                    'type'              => 'string',
                    'default'           => '',
                    'validate_callback' => [ __CLASS__, 'valid_category' ],
                ],
                'empty'    => [
                    'type'    => 'string',
                    'default' => '',
                    'enum'    => [ '', 'show', 'hide' ],
                ],
                'shading'  => [
                    'type'    => 'string',
                    'default' => '',
                    'enum'    => [ '', 'steps', 'gradient' ],
                ],
                'labels'   => [
                    'type'    => 'string',
                    'default' => '',
                    'enum'    => [ '', 'show', 'hide' ],
                ],
                'flags'    => [
                    'type'    => 'string',
                    'default' => '',
                    'enum'    => [ '', 'show', 'hide' ],
                ],
                'template' => [
                    'type'    => 'string',
                    'default' => 'detailed',
                    'enum'    => [ 'detailed', 'simple' ],
                ],
                'icons'    => [
                    'type'    => 'string',
                    'default' => 'auto',
                    'enum'    => [ 'auto', 'true', 'false' ],
                ],
                'instance' => [
                    'type'    => 'integer',
                    'default' => 1,
                    'minimum' => 1,
                    'maximum' => 50,
                ],
                'page'     => [
                    'type'    => 'integer',
                    'default' => 1,
                    'minimum' => 1,
                    'maximum' => self::MAX_PAGE,
                ],
                'append'   => [
                    'type'    => 'boolean',
                    'default' => false,
                ],
                'url'      => [
                    'type'              => 'string',
                    'default'           => '/',
                    'validate_callback' => [ __CLASS__, 'valid_url' ],
                ],
            ],
        ] );
    }

    /**
     * A region to show: '' for the map's start, 'world' or a region ID.
     *
     * @since  1.0.0
     * @param  mixed $value The submitted value.
     * @return bool
     */
    public static function valid_region( $value ) {
        return '' === $value || '' !== Attributes::region_id( $value );
    }

    /**
     * Where the map starts: 'auto', 'world' or a region ID.
     *
     * @since  1.0.0
     * @param  mixed $value The submitted value.
     * @return bool
     */
    public static function valid_start( $value ) {
        return 'auto' === $value || '' !== Attributes::region_id( $value );
    }

    /**
     * Keep the public category filter bounded before it is parsed.
     *
     * @since  1.0.0
     * @param  mixed $value The submitted value.
     * @return bool
     */
    public static function valid_category( $value ) {
        return is_string( $value ) && strlen( $value ) <= Attributes::MAX_CATEGORY_LENGTH;
    }

    /**
     * The page the links are built on: a path on this site with an optional
     * query string, never another host.
     *
     * @since  1.0.0
     * @param  mixed $value The submitted value.
     * @return bool
     */
    public static function valid_url( $value ) {
        return is_string( $value ) && strlen( $value ) <= 2000 && 1 === preg_match( '#^/(?!/)[^\s\\\\]*$#D', $value );
    }

    /**
     * Render the map's parts.
     *
     * @since  1.0.0
     * @param  \WP_REST_Request $request The request.
     * @return \WP_REST_Response
     */
    public function view( $request ) {
        $atts = Attributes::sanitize( [
            'region'   => $request['start'],
            'category' => $request['category'],
            'empty'    => $request['empty'],
            'template' => $request['template'],
            'icons'    => $request['icons'],
            'shading'  => $request['shading'],
            'labels'   => $request['labels'],
            'flags'    => $request['flags'],
        ], $this->plugin->settings()->get() );

        // "Show more": only that page's cards, added below the ones shown.
        if ( $request['append'] ) {
            return rest_ensure_response( $this->plugin->renderer()->more( $atts, (string) $request['region'], (int) $request['instance'], (int) $request['page'], (string) $request['url'] ) );
        }

        $parts = $this->plugin->renderer()->view( $atts, (string) $request['region'], (int) $request['instance'], (int) $request['page'], (string) $request['url'] );

        // On the region page the tab title names the region too.
        $urls = $this->plugin->region_urls();

        if ( $urls->applies( (string) $request['url'], (int) $request['instance'] ) ) {
            $parts['title_label'] = $urls->title_label( (string) $parts['region'] );
        }

        return rest_ensure_response( $parts );
    }
}
