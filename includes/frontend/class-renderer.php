<?php
/**
 * Renders region map components including SVG, breadcrumbs, legend, and store panels.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Admin\Page;
use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Renderer {

    /**
     * What a path string may hold before it is printed.
     *
     * @since 1.0.0
     * @var   string
     */
    const PATH_PATTERN = '/^[MLHVZmlhvz0-9.,\s-]+$/';

    /**
     * The parts the script swaps, in page order.
     *
     * @since 1.0.0
     * @var   string[]
     */
    const PARTS = [ 'breadcrumb', 'svg', 'legend', 'panel' ];

    /**
     * The booted engine.
     *
     * @since 1.0.0
     * @var   Plugin
     */
    private $plugin;

    /**
     * Countries left off the world map. Antarctica takes a strip across its
     * whole bottom, and no store is there.
     *
     * @since 1.0.0
     * @var   string[]
     */
    const HIDDEN_COUNTRIES = [ 'AQ' ];

    /**
     * The most store cards a full load of a region renders: the last ones
     * up to its page. "Show more" adds one page at a time instead.
     *
     * @since 1.0.0
     * @var   int
     */
    const WINDOW = 100;

    /**
     * The stores of a region.
     *
     * @since 1.0.0
     * @var   Store_List
     */
    private $stores;

    /**
     * Maps rendered so far in this request.
     *
     * @since 1.0.0
     * @var   int
     */
    private $instances = 0;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param Plugin     $plugin The booted engine.
     * @param Store_List $stores The stores of a region.
     */
    public function __construct( Plugin $plugin, Store_List $stores ) {
        $this->plugin = $plugin;
        $this->stores = $stores;
    }

    /**
     * The stores of a region.
     *
     * @since  1.0.0
     * @return Store_List
     */
    public function stores() {
        return $this->stores;
    }

    /**
     * The query argument that holds a map's region: wpsl_region for the
     * first map on a page, wpsl_region_2 for the second, and so on.
     *
     * @since  1.0.0
     * @param  int $instance The map's number on the page, from 1.
     * @return string
     */
    public static function param( $instance ) {
        return 1 === (int) $instance ? 'wpsl_region' : 'wpsl_region_' . (int) $instance;
    }

    /**
     * The query argument that holds how far a map's store list is shown.
     *
     * @since  1.0.0
     * @param  int $instance The map's number on the page, from 1.
     * @return string
     */
    public static function page_param( $instance ) {
        return self::param( $instance ) . '_page';
    }

    /**
     * Number the next map on the page.
     *
     * @since  1.0.0
     * @return int
     */
    public function next_instance() {
        return ++$this->instances;
    }

    /**
     * The countries of the world map: ID => name.
     *
     * @since  1.0.0
     * @return array
     */
    public function country_names() {
        $world = $this->plugin->packs()->get( 'world', 'display' );

        return isset( $world['names'] ) && is_array( $world['names'] ) ? $world['names'] : [];
    }

    /**
     * Gets geometry data for a view (world, group, or country).
     *
     * @since  1.0.0
     * @param  string $key 'world', group key, or a country code.
     * @return array|null [ 'viewBox' => ..., 'regions' => [ [ 'id', 'd' ] ], 'offmap' => [], 'names' => [] ]
     */
    public function geometry( $key ) {
        if ( Region_Groups::is_group( $key ) ) {
            return $this->group_geometry( $key );
        }

        $pack = $this->plugin->packs()->get( $key, 'display' );

        if ( ! isset( $pack['views'][ $key ]['regions'], $pack['views'][ $key ]['viewBox'] ) || ! is_array( $pack['views'][ $key ]['regions'] ) ) {
            return null;
        }

        $view   = $pack['views'][ $key ];
        $offmap = isset( $view['offmap'] ) && is_array( $view['offmap'] ) ? $view['offmap'] : [];

        if ( 'world' !== $key && count( $view['regions'] ) + count( $offmap ) < 2 ) {
            return null;
        }

        $regions = $view['regions'];
        $box     = (string) $view['viewBox'];

        if ( 'world' === $key ) {
            list( $regions, $box ) = $this->without_hidden_countries( $regions, $box );
        }

        return [
            'viewBox' => $box,
            'regions' => $regions,
            'offmap'  => $offmap,
            'names'   => isset( $pack['names'] ) && is_array( $pack['names'] ) ? $pack['names'] : [],
        ];
    }

    /**
     * The view of a group of countries, cut from the world view. Kept for
     * the request: a map and its REST swaps ask for it more than once.
     *
     * @since  1.0.0
     * @param  string $key A group, see Region_Groups.
     * @return array|null Like geometry().
     */
    private function group_geometry( $key ) {
        static $views = [];

        if ( array_key_exists( $key, $views ) ) {
            return $views[ $key ];
        }

        $pack  = $this->plugin->packs()->group( $key );
        $world = $pack ? $this->geometry( 'world' ) : null;

        if ( ! $pack || ! $world ) {
            $views[ $key ] = null;

            return null;
        }

        $views[ $key ] = [
            'viewBox' => (string) $pack['view']['viewBox'],
            'regions' => $pack['view']['regions'],
            'offmap'  => isset( $pack['view']['offmap'] ) && is_array( $pack['view']['offmap'] ) ? $pack['view']['offmap'] : [],
            'names'   => $world['names'],
            'states'  => isset( $pack['states'] ) && is_array( $pack['states'] ) ? $pack['states'] : [],
        ];

        return $views[ $key ];
    }

    /**
     * Gets store counts per country in a regional group, filtering transcontinental states.
     *
     * @since  1.0.0
     * @param  string     $key        Regional group key.
     * @param  array|null $geometry   From geometry(), containing applicable states.
     * @param  string[]   $categories Store category slugs, or [] for all stores.
     * @return array Country ID => stores, only countries with stores.
     */
    private function group_counts( $key, $geometry, $categories ) {
        $counts = array_intersect_key( $this->plugin->counts()->get( 'country', $categories ), array_flip( Region_Groups::countries( $key ) ) );
        $split  = $geometry && ! empty( $geometry['states'] ) ? $geometry['states'] : [];

        if ( ! $split ) {
            return $counts;
        }

        $states = $this->plugin->counts()->get( 'admin1', $categories );

        foreach ( $split as $country => $ids ) {
            $count = array_sum( array_intersect_key( $states, array_flip( (array) $ids ) ) );

            if ( $count > 0 && isset( $counts[ $country ] ) ) {
                $counts[ $country ] = $count;
            } else {
                unset( $counts[ $country ] );
            }
        }

        return $counts;
    }

    /**
     * The world view without the countries in HIDDEN_COUNTRIES, its height
     * cut to the lowest country left. The bundled files are checked against
     * their checksums, so the world file itself stays as it is.
     *
     * @since  1.0.0
     * @param  array  $regions The world's regions: [ 'id', 'd' ], d with absolute M and L commands.
     * @param  string $box     The world's viewBox, "0 0 1000 487".
     * @return array [ regions, viewBox ]
     */
    private function without_hidden_countries( $regions, $box ) {
        $kept = array_values( array_filter( $regions, function ( $region ) {
            return ! isset( $region['id'] ) || ! in_array( $region['id'], self::HIDDEN_COUNTRIES, true );
        } ) );

        $parts = array_map( 'floatval', preg_split( '/[\s,]+/', trim( $box ) ) );

        if ( count( $kept ) === count( $regions ) || 4 !== count( $parts ) ) {
            return [ $kept, $box ];
        }

        $paths = implode( ' ', array_map( function ( $region ) {
            return isset( $region['d'] ) && is_string( $region['d'] ) ? $region['d'] : '';
        }, $kept ) );

        // Every point is "x,y"; the lowest one sets the new bottom, with a little room for the outlines.
        if ( ! preg_match_all( '/-?\d+(?:\.\d+)?,(-?\d+(?:\.\d+)?)/', $paths, $points ) ) {
            return [ $kept, $box ];
        }

        $bottom = max( array_map( 'floatval', $points[1] ) ) + 4;
        $height = min( $parts[3], (float) ceil( $bottom - $parts[1] ) );

        return [ $kept, implode( ' ', [ $parts[0] + 0, $parts[1] + 0, $parts[2] + 0, $height + 0 ] ) ];
    }

    /**
     * The region a map starts at: 'world' or a region ID. 'auto' is the
     * country when every store is in one country, otherwise the world.
     *
     * @since  1.0.0
     * @param  array $atts The map's cleaned attributes.
     * @return string
     */
    public function start( $atts ) {
        if ( 'auto' !== $atts['region'] ) {
            return $atts['region'];
        }

        $countries = $this->plugin->counts()->get( 'country', $atts['category'] );

        return 1 === count( $countries ) ? (string) key( $countries ) : 'world';
    }

    /**
     * The nearest region at or above $id that this map can show.
     *
     * @since  1.0.0
     * @param  string $id   'world' or a region ID.
     * @param  string $root 'world' or the country the map is limited to.
     * @return string 'world' or a region ID.
     */
    public function nearest( $id, $root ) {
        $country = substr( $id, 0, 2 );

        if ( 'world' === $id || Region_Groups::is_group( $id ) || ! isset( $this->country_names()[ $country ] ) ) {
            return $root;
        }

        $state = explode( '~', $id, 2 )[0];

        if ( $state === $country ) {
            return $country;
        }

        $view = $this->geometry( $country );

        if ( $view && ( in_array( $state, array_column( $view['regions'], 'id' ), true ) || in_array( $state, $view['offmap'], true ) ) ) {
            return $state;
        }

        return $country;
    }

    /**
     * Work out what a map shows.
     *
     * An unknown or outdated region shows the nearest level above it. A
     * region outside a map that starts at a country shows the start.
     *
     * @since  1.0.0
     * @param  array  $atts      The map's cleaned attributes.
     * @param  string $requested The region asked for, or '' for the start.
     * @return array {
     *     @type string $start    Where the map starts: 'world' or a region ID.
     *     @type string $root     'world', or the country the map is limited to.
     *     @type string $current  The region shown: 'world' or a region ID.
     *     @type string $view     The view drawn: 'world' or a country code.
     *     @type string $selected The region outlined on the map, or ''.
     *     @type string $list     The region whose stores are listed, or '' to list regions.
     *     @type string $level    The level of $list: 'country' or 'admin1', or ''.
     * }
     */
    public function resolve( $atts, $requested ) {
        $start = $this->start( $atts );
        $group = Region_Groups::is_group( $start ) && $this->geometry( $start ) ? $start : '';
        $start = '' !== $group ? $group : $this->nearest( $start, 'world' );
        $root  = 'world' === $start || '' !== $group ? $start : substr( $start, 0, 2 );
        $id    = Attributes::region_id( $requested );
        $id    = '' === $id ? $start : $this->nearest( $id, $root );

        // A map that starts at a group stays inside its countries, one that starts at a country inside that country.
        if ( '' !== $group ) {
            if ( $id !== $group && ! in_array( substr( $id, 0, 2 ), Region_Groups::countries( $group ), true ) ) {
                $id = $start;
            }
        } elseif ( 'world' !== $root && ( 'world' === $id || substr( $id, 0, 2 ) !== $root ) ) {
            $id = $start;
        }

        $state = [
            'start'    => $start,
            'root'     => $root,
            'current'  => $id,
            'view'     => 'world',
            'selected' => '',
            'list'     => '',
            'level'    => '',
        ];

        if ( 'world' === $id ) {
            return $state;
        }

        if ( $id === $group ) {
            return array_merge( $state, [ 'view' => $group ] );
        }

        $country = substr( $id, 0, 2 );
        $view    = $this->geometry( $country );

        // A country without a state map is listed on the map it was clicked on: the group's, or the world's.
        if ( ! $view ) {
            return array_merge( $state, [ 'view' => '' !== $group ? $group : 'world', 'selected' => $country, 'list' => $country, 'level' => 'country' ] );
        }

        $state['view'] = $country;

        if ( $id !== $country ) {
            $drawn             = in_array( $id, array_column( $view['regions'], 'id' ), true );
            $state['selected'] = $drawn ? $id : '';
            $state['list']     = $id;
            $state['level']    = 'admin1';
        }

        return $state;
    }

    /**
     * The URL of a map at a region.
     *
     * @since  1.0.0
     * @param  string $base     The page URL the links are built on.
     * @param  int    $instance The map's number on the page.
     * @param  string $region   The region, or '' for the map's start.
     * @param  int    $page     How far the store list is shown, from 1.
     * @return string Not escaped.
     */
    public static function url( $base, $instance, $region = '', $page = 1 ) {
        // On the region page, the first map's links are clean paths.
        $plugin = Plugin::instance();
        $clean  = $plugin ? $plugin->region_urls()->build( $base, $instance, $region, $page ) : null;

        if ( null !== $clean ) {
            return $clean;
        }

        $url  = remove_query_arg( [ self::param( $instance ), self::page_param( $instance ) ], $base );
        $args = [];

        if ( '' !== $region ) {
            $args[ self::param( $instance ) ] = $region;
        }

        if ( $page > 1 ) {
            $args[ self::page_param( $instance ) ] = (int) $page;
        }

        return $args ? add_query_arg( $args, $url ) : $url;
    }

    /**
     * "14 stores".
     *
     * @since  1.0.0
     * @param  int $count The number of stores.
     * @return string Not escaped.
     */
    public static function stores_text( $count ) {
        /* translators: %s: number of stores */
        return sprintf( _n( '%s store', '%s stores', $count, 'easyregions-store-locator-maps' ), number_format_i18n( $count ) );
    }

    /**
     * Where a region with $count stores sits between the lightest and the
     * darkest shade, in per cent, on the same logarithmic scale as shade():
     * 0 for 1 store, 100 for the most. The gradient shading mixes the two
     * shades by it.
     *
     * @since  1.0.0
     * @param  int $count The region's stores, at least 1.
     * @param  int $max   The most stores any region in the view has.
     * @return int
     */
    public static function mix( $count, $max ) {
        if ( $max <= 1 || $count >= $max ) {
            return 100;
        }

        return max( 0, min( 100, (int) round( 100 * log( max( 1, $count ) ) / log( $max ) ) ) );
    }

    /**
     * The shade of a region with $count stores, from 1 (fewest) to 5 (most),
     * on a logarithmic scale up to $max.
     *
     * @since  1.0.0
     * @param  int $count The region's stores, at least 1.
     * @param  int $max   The most stores any region in the view has.
     * @return int
     */
    public static function shade( $count, $max ) {
        if ( $max <= 1 || $count >= $max ) {
            return 5;
        }

        return max( 1, min( 5, 1 + (int) floor( 4 * log( max( 1, $count ) ) / log( $max ) ) ) );
    }

    /**
     * One page of a region's store cards, for "Show more": the cards to add
     * below the ones shown, and the link to the page after it. Only the
     * cards of that page are rendered, so every request costs the same.
     *
     * @since  1.0.0
     * @param  array  $atts      The map's cleaned attributes.
     * @param  string $requested The region whose stores are listed.
     * @param  int    $instance  The map's number on the page.
     * @param  int    $page      The page, from 2.
     * @param  string $base      The page URL the links are built on.
     * @return array { stores: the cards as <li> HTML, more: the next link or '' }
     */
    public function more( $atts, $requested, $instance, $page, $base ) {
        $state = $this->resolve( $atts, $requested );
        $parts = [ 'stores' => '', 'more' => '' ];

        if ( $state['list'] ) {
            $pages = max( 1, (int) ceil( $this->stores->total( $state['level'], $state['list'], $atts['category'] ) / Store_List::PER_PAGE ) );

            // A page past the last one ( stores were removed since the list was shown ) adds nothing: its cards are on the page already.
            if ( (int) $page > $pages ) {
                return $parts;
            }

            $page  = max( 1, min( (int) $page, Rest_Controller::MAX_PAGE ) );
            $shown = $this->stores->slice( $state['level'], $state['list'], $atts['category'], ( $page - 1 ) * Store_List::PER_PAGE, Store_List::PER_PAGE );

            _prime_post_caches( $shown, false, true );

            foreach ( $shown as $id ) {
                $parts['stores'] .= $this->stores->entry( $id, $atts );
            }

            if ( $page < $pages ) {
                $parts['more'] = $this->more_link( $base, $instance, $state['current'], $page + 1 );
            }
        }

        /**
         * Filters a page of store cards added by "Show more".
         *
         * @since 1.0.0
         * @param array  $parts     The parts: stores, more.
         * @param array  $state     What the map shows, from resolve().
         * @param array  $atts      The map's cleaned attributes.
         * @param int    $instance  The map's number on the page.
         * @param int    $page      The page.
         */
        return (array) apply_filters( 'wpsl_region_maps_more', $parts, $state, $atts, $instance, $page );
    }

    /**
     * The "Show more" link to a page of a region's stores.
     *
     * @since  1.0.0
     * @param  string $base     The page URL the links are built on.
     * @param  int    $instance The map's number on the page.
     * @param  string $region   The region whose stores are listed.
     * @param  int    $page     The page the link shows.
     * @return string
     */
    private function more_link( $base, $instance, $region, $page ) {
        return '<a class="wpsl-region-map__more" href="' . esc_url( self::url( $base, $instance, $region, $page ) ) . '" data-region="' . esc_attr( $region ) . '" data-page="' . (int) $page . '">' . esc_html__( 'Show more', 'easyregions-store-locator-maps' ) . '</a>';
    }

    /**
     * The parts of a map at a region.
     *
     * @since  1.0.0
     * @param  array  $atts      The map's cleaned attributes.
     * @param  string $requested The region asked for, or '' for the start.
     * @param  int    $instance  The map's number on the page.
     * @param  int    $page      How far the store list is shown, from 1.
     * @param  string $base      The page URL the links are built on.
     * @return array {
     *     @type string $region     The region shown: 'world' or a region ID.
     *     @type string $title      Its name.
     *     @type string $announce   What a screen reader announces after a swap.
     *     @type string $breadcrumb HTML.
     *     @type string $svg        HTML.
     *     @type string $legend     HTML.
     *     @type string $panel      HTML.
     * }
     */
    public function view( $atts, $requested, $instance, $page, $base ) {
        $state = $this->resolve( $atts, $requested );
        $parts = $this->render_view( $atts, $state, $instance, $page, $base );

        /**
         * Filters the parts of a rendered map. WP Store Locator Pro adds its
         * store dots and info cards here.
         *
         * @since 1.0.0
         * @param array  $parts     The parts: region, title, announce, breadcrumb, svg, legend, panel.
         * @param array  $state     What the map shows, from resolve().
         * @param array  $atts      The map's cleaned attributes.
         * @param int    $instance  The map's number on the page.
         * @param string $requested The region asked for.
         */
        return (array) apply_filters( 'wpsl_region_maps_view', $parts, $state, $atts, $instance, $requested );
    }

    /**
     * Render the parts of a map at a region.
     *
     * @since  1.0.0
     * @param  array  $atts     The map's cleaned attributes.
     * @param  array  $state    What the map shows, from resolve().
     * @param  int    $instance The map's number on the page.
     * @param  int    $page     How far the store list is shown, from 1.
     * @param  string $base     The page URL the links are built on.
     * @return array  The parts, as view() returns them.
     */
    private function render_view( $atts, $state, $instance, $page, $base ) {
        $countries = $this->country_names();

        if ( 'world' === $state['view'] ) {
            $geometry = $this->geometry( 'world' );
            $names    = $countries;
            $counts   = $this->plugin->counts()->get( 'country', $atts['category'] );
        } elseif ( Region_Groups::is_group( $state['view'] ) ) {
            $geometry = $this->geometry( $state['view'] );
            $names    = $countries;
            $counts   = $this->group_counts( $state['view'], $geometry, $atts['category'] );
        } else {
            $geometry = $this->geometry( $state['view'] );
            $names    = $geometry['names'];
            $counts   = [];

            foreach ( $this->plugin->counts()->get( 'admin1', $atts['category'] ) as $id => $count ) {
                if ( 0 === strpos( (string) $id, $state['view'] . '-' ) ) {
                    $counts[ $id ] = $count;
                }
            }
        }

        $crumbs = $this->crumbs( $state, $countries, $names );
        $title  = end( $crumbs )['name'];

        // A country shown on its own gets its flag before its name; a state shows it in the breadcrumb.
        $flag = 'show' === $atts['flags'] && preg_match( '/^[A-Z]{2}$/', $state['current'] ) ? self::flag( $state['current'] ) : '';

        if ( $state['list'] ) {
            $total = $this->stores->total( $state['level'], $state['list'], $atts['category'] );
            $panel = $this->store_panel( $title, $total, $state, $atts, $instance, $page, $base, $flag );
        } else {
            $panel = $this->region_panel( $title, $counts, $names, $geometry, $instance, $base, $atts, $flag );
            $total = array_sum( $counts );
        }

        return [
            'region'     => $state['current'],
            'title'      => $title,
            /* translators: 1: region name, 2: e.g. "14 stores" */
            'announce'   => sprintf( __( '%1$s: %2$s', 'easyregions-store-locator-maps' ), $title, self::stores_text( $total ) ),
            'breadcrumb' => $this->breadcrumb( $crumbs, $instance, $base, 'show' === $atts['flags'] ),
            'svg'        => $geometry ? $this->svg( $geometry, $names, $counts, $state, $atts, $instance, $base, $title ) : '',
            'legend'     => $this->legend( $counts, $atts ),
            'panel'      => $panel,
        ];
    }

    /**
     * A whole map, as the shortcode and the block print it.
     *
     * @since  1.0.0
     * @param  array  $atts      The map's cleaned attributes.
     * @param  int    $instance  The map's number on the page.
     * @param  string $requested The region asked for, or '' for the start.
     * @param  int    $page      How far the store list is shown, from 1.
     * @param  string $base      The page URL the links are built on.
     * @return string HTML.
     */
    public function map( $atts, $instance, $requested, $page, $base ) {
        $parts = $this->view( $atts, $requested, $instance, $page, $base );

        $html  = '<div class="wpsl-region-map" id="wpsl-region-map-' . (int) $instance . '" data-instance="' . (int) $instance . '"';

        // On the region page the region is in the path, not the query: the script reads it here.
        if ( $this->plugin->region_urls()->applies( $base, $instance ) ) {
            $html .= ' data-requested="' . esc_attr( $requested ) . '"';
            $html .= ' data-title="' . esc_attr( $this->plugin->region_urls()->base_title() ) . '" data-title-format="' . esc_attr( Region_Urls::title_format() ) . '"';
        }

        // This map's own height cap, over the site's setting.
        if ( ! empty( $atts['height'] ) ) {
            $html .= ' style="--wpsl-region-map-height:' . (int) $atts['height'] . 'px"';
        }

        $html .= ' data-atts="' . esc_attr( (string) wp_json_encode( Attributes::to_strings( $atts ) ) ) . '" data-region="' . esc_attr( $parts['region'] ) . '">';
        $html .= $this->tagging_notice();
        $html .= '<nav class="wpsl-region-map__breadcrumb" data-part="breadcrumb" aria-label="' . esc_attr__( 'Map level', 'easyregions-store-locator-maps' ) . '">' . $parts['breadcrumb'] . '</nav>';
        $html .= '<div class="wpsl-region-map__body"><div class="wpsl-region-map__map"' . self::ratio_style( $parts['svg'] ) . '>';
        $html .= '<div class="wpsl-region-map__canvas" data-part="svg">' . $parts['svg'] . '</div>';
        $html .= '<div class="wpsl-region-map__legend" data-part="legend">' . $parts['legend'] . '</div>';
        $html .= '<div class="wpsl-region-map__tooltip" hidden></div>';
        $html .= '</div><div class="wpsl-region-map__panel" data-part="panel">' . $parts['panel'] . '</div></div>';
        $html .= '<div class="wpsl-region-map__status" aria-live="polite"></div>';
        $html .= '</div>';

        return $html;
    }

    /**
     * The map box's shape, as region-map.js sets it after a level change:
     * the SVG's viewBox width divided by its height.
     *
     * @since  1.0.0
     * @param  string $svg The SVG part.
     * @return string A style attribute, or '' without a viewBox.
     */
    public static function ratio_style( $svg ) {
        if ( ! preg_match( '/viewBox="[-\d.]+ [-\d.]+ ([\d.]+) ([\d.]+)"/', (string) $svg, $size ) || (float) $size[2] <= 0 ) {
            return '';
        }

        return ' style="--wpsl-region-ratio:' . esc_attr( (string) round( (float) $size[1] / (float) $size[2], 4 ) ) . '"';
    }

    /**
     * For admins only, while stores wait to be tagged: how many aren't on
     * the map yet, with a link to the progress. Visitors never see it.
     *
     * @since  1.0.0
     * @return string HTML, or '' when there is nothing to say.
     */
    private function tagging_notice() {
        if ( ! current_user_can( Page::CAPABILITY ) ) {
            return '';
        }

        $queued = count( $this->plugin->queue()->ids( false ) );

        if ( ! $queued ) {
            return '';
        }

        /* translators: %s: number of stores */
        $text = sprintf( _n( '%s store is not on the map yet: it is still being tagged with its country and state.', '%s stores are not on the map yet: they are still being tagged with their country and state.', $queued, 'easyregions-store-locator-maps' ), number_format_i18n( $queued ) );

        return '<p class="wpsl-region-map__notice">' . esc_html( $text ) . ' <a href="' . esc_url( Page::url() ) . '">' . esc_html__( 'See the progress', 'easyregions-store-locator-maps' ) . '</a></p>';
    }

    /**
     * The breadcrumb trail: World › United States › California.
     *
     * @since  1.0.0
     * @param  array $state     What the map shows, from resolve().
     * @param  array $countries Country ID => name.
     * @param  array $names     The view's region names.
     * @return array[] [ 'id' => region ('' for the start), 'name' => name ]
     */
    private function crumbs( $state, $countries, $names ) {
        $crumbs = [];

        if ( 'world' === $state['root'] ) {
            $crumbs[] = [ 'id' => 'world', 'name' => __( 'World', 'easyregions-store-locator-maps' ) ];
        } elseif ( Region_Groups::is_group( $state['root'] ) ) {
            $crumbs[] = [ 'id' => $state['root'], 'name' => Region_Groups::name( $state['root'] ) ];
        }

        if ( 'world' !== $state['current'] && ! Region_Groups::is_group( $state['current'] ) ) {
            $country  = substr( $state['current'], 0, 2 );
            $crumbs[] = [ 'id' => $country, 'name' => isset( $countries[ $country ] ) ? (string) $countries[ $country ] : $country, 'flag' => $country ];

            if ( $state['current'] !== $country ) {
                $crumbs[] = [ 'id' => $state['current'], 'name' => isset( $names[ $state['current'] ] ) ? (string) $names[ $state['current'] ] : $state['current'] ];
            }
        }

        // A crumb for where the map starts links without a region.
        if ( $crumbs && $crumbs[0]['id'] === $state['start'] ) {
            $crumbs[0]['id'] = '';
        }

        return $crumbs;
    }

    /**
     * A country's flag, before its name: decorative, so screen readers skip it.
     *
     * @since  1.0.0
     * @param  string $country A region ID; only a country code has a flag.
     * @return string An <img>, or '' when the region is no country with a flag.
     */
    private static function flag( $country ) {
        $url = Flags::url( $country );

        return '' !== $url ? '<img class="wpsl-region-map__flag" src="' . esc_url( $url ) . '" alt="" width="20" height="20" loading="lazy" decoding="async">' : '';
    }

    /**
     * The breadcrumb HTML: every crumb but the last is a link.
     *
     * @since  1.0.0
     * @param  array[] $crumbs   From crumbs().
     * @param  int     $instance The map's number on the page.
     * @param  string  $base     The page URL the links are built on.
     * @param  bool    $flags    Whether a country's crumb shows its flag.
     * @return string
     */
    private function breadcrumb( $crumbs, $instance, $base, $flags = false ) {
        $html = '<ol>';
        $last = count( $crumbs ) - 1;

        foreach ( $crumbs as $i => $crumb ) {
            $flag = $flags && isset( $crumb['flag'] ) ? self::flag( $crumb['flag'] ) : '';

            if ( $i === $last ) {
                $html .= '<li><span aria-current="location">' . $flag . esc_html( $crumb['name'] ) . '</span></li>';
            } else {
                $html .= '<li><a href="' . esc_url( self::url( $base, $instance, $crumb['id'] ) ) . '" data-region="' . esc_attr( $crumb['id'] ) . '">' . $flag . esc_html( $crumb['name'] ) . '</a></li>';
            }
        }

        return $html . '</ol>';
    }

    /**
     * The SVG of a view: a link around every region with stores, a muted
     * shape for the others (unless they are hidden).
     *
     * @since  1.0.0
     * @param  array  $geometry From geometry().
     * @param  array  $names    Region ID => name.
     * @param  array  $counts   Region ID => stores.
     * @param  array  $state    What the map shows, from resolve().
     * @param  array  $atts     The map's cleaned attributes.
     * @param  int    $instance The map's number on the page.
     * @param  string $base     The page URL the links are built on.
     * @param  string $title    The name of the region shown.
     * @return string
     */
    private function svg( $geometry, $names, $counts, $state, $atts, $instance, $base, $title ) {
        $max   = $counts ? max( $counts ) : 0;
        if ( 'world' === $state['view'] ) {
            $label = __( 'World map', 'easyregions-store-locator-maps' );
        } else {
            $place = Region_Groups::is_group( $state['view'] ) ? Region_Groups::name( $state['view'] ) : ( isset( $names[ $state['view'] ] ) ? $names[ $state['view'] ] : $title );
            /* translators: %s: country or continent name */
            $label = sprintf( __( 'Map of %s', 'easyregions-store-locator-maps' ), $place );
        }

        $html  = '<svg class="wpsl-region-map__svg" viewBox="' . esc_attr( $geometry['viewBox'] ) . '" role="group" aria-label="' . esc_attr( $label ) . '">';

        $selected_link = '';

        foreach ( $geometry['regions'] as $region ) {
            if ( ! isset( $region['id'], $region['d'] ) || ! is_string( $region['d'] ) || ! preg_match( self::PATH_PATTERN, $region['d'] ) ) {
                continue;
            }

            $id    = (string) $region['id'];
            $count = isset( $counts[ $id ] ) ? (int) $counts[ $id ] : 0;

            if ( $count > 0 ) {
                $name     = isset( $names[ $id ] ) ? (string) $names[ $id ] : $id;
                $selected = $id === $state['selected'];
                $gradient = 'gradient' === $atts['shading'];
                $class    = 'wpsl-region-map__region ' . ( $gradient ? 'wpsl-region-map__region--mix' : 'wpsl-region-map__region--s' . self::shade( $count, $max ) ) . ( $selected ? ' is-selected' : '' );

                $link = '<a href="' . esc_url( self::url( $base, $instance, $id ) ) . '" class="' . esc_attr( $class ) . '" data-region="' . esc_attr( $id ) . '"'
                    . ( $gradient ? ' style="--wpsl-region-mix:' . esc_attr( self::mix( $count, $max ) ) . '%"' : '' )
                    . ( $selected ? ' aria-current="location"' : '' )
                    . ' aria-label="' . esc_attr( $name . ', ' . self::stores_text( $count ) ) . '"><path d="' . esc_attr( $region['d'] ) . '"/></a>';

                // The selected region goes last: SVG paints in order, and a later neighbour would cover half its border.
                if ( $selected ) {
                    $selected_link = $link;
                } else {
                    $html .= $link;
                }
            } elseif ( 'show' === $atts['empty'] ) {
                $html .= '<path class="wpsl-region-map__region wpsl-region-map__region--empty" aria-hidden="true" d="' . esc_attr( $region['d'] ) . '"/>';
            }
        }

        // The world map has no counts: only its largest countries have room for one, so they would not add up.
        return $html . $selected_link . ( 'show' === $atts['labels'] && 'world' !== $state['view'] ? $this->labels( $geometry, $counts, $state ) : '' ) . '</svg>';
    }

    /**
     * Renders SVG label text elements showing store counts for regions.
     *
     * @since  1.0.0
     * @param  array $geometry From geometry().
     * @param  array $counts   Region ID => stores.
     * @param  array $state    Current map state from resolve().
     * @return string The SVG group, or '' when no region has stores.
     */
    private function labels( $geometry, $counts, $state ) {
        $font   = Labels::font_size( $geometry['viewBox'] );
        $points = Labels::points( $state['view'], $geometry['regions'], $this->plugin->manifest()->data_version(), array_keys( array_filter( $counts ) ) );
        $labels = [];
        $html   = '';

        foreach ( $counts as $id => $count ) {
            if ( $count > 0 && isset( $points[ $id ] ) ) {
                $labels[ $id ] = [ $points[ $id ][0], $points[ $id ][1], $points[ $id ][2], number_format_i18n( (int) $count ), (int) $count ];
            }
        }

        // Only a country's states get smaller numbers; a smaller one carries its own size.
        foreach ( Labels::place( $labels, $font, 1 === preg_match( '/^[A-Z]{2}$/', (string) $state['view'] ) ) as $label ) {
            $size  = (float) $label[2] < $font ? ' font-size="' . esc_attr( $label[2] ) . '"' : '';
            $html .= '<text x="' . esc_attr( $label[0] ) . '" y="' . esc_attr( $label[1] ) . '"' . $size . '>' . esc_html( $label[3] ) . '</text>';
        }

        return '' !== $html ? '<g class="wpsl-region-map__labels" aria-hidden="true" font-size="' . esc_attr( $font ) . '">' . $html . '</g>' : '';
    }

    /**
     * The legend: five shades from 1 to the highest count, and "No stores".
     *
     * @since  1.0.0
     * @param  array $counts Region ID => stores.
     * @param  array $atts   The map's cleaned attributes.
     * @return string
     */
    private function legend( $counts, $atts ) {
        $max  = $counts ? (int) max( $counts ) : 0;
        $html = '';

        if ( $max > 0 ) {
            $html .= '<span class="wpsl-region-map__legend-scale">';
            $html .= '<span class="wpsl-region-map__legend-label">' . esc_html( number_format_i18n( 1 ) ) . '</span>';

            // The gradient is one bar from the lightest shade to the darkest, the steps one swatch each.
            if ( 'gradient' === $atts['shading'] ) {
                $html .= '<span class="wpsl-region-map__legend-gradient"></span>';
            } else {
                for ( $shade = 1; $shade <= 5; $shade++ ) {
                    $html .= '<span class="wpsl-region-map__swatch wpsl-region-map__region--s' . $shade . '"></span>';
                }
            }

            $html .= '<span class="wpsl-region-map__legend-label">' . esc_html( number_format_i18n( $max ) ) . '</span>';
            $html .= '</span>';
        }

        if ( 'show' === $atts['empty'] ) {
            $html .= '<span class="wpsl-region-map__legend-empty"><span class="wpsl-region-map__swatch wpsl-region-map__region--empty"></span>' . esc_html__( 'No stores', 'easyregions-store-locator-maps' ) . '</span>';
        }

        return $html;
    }

    /**
     * The panel when no single region is chosen: the view's regions with
     * stores, drawn or overseas. A region without a name shows its ID.
     *
     * @since  1.0.0
     * @param  string     $title    The name of the region shown.
     * @param  array      $counts   Region ID => stores.
     * @param  array      $names    Region ID => name.
     * @param  array|null $geometry From geometry().
     * @param  int        $instance The map's number on the page.
     * @param  string     $base     The page URL the links are built on.
     * @return string
     */
    private function region_panel( $title, $counts, $names, $geometry, $instance, $base, $atts = [], $flag = '' ) {
        $html  = '<h2 class="wpsl-region-map__heading" tabindex="-1">' . $flag . esc_html( $title ) . '</h2>';
        $flags = isset( $atts['flags'] ) && 'show' === $atts['flags'];

        if ( ! $counts ) {
            return $html . '<p class="wpsl-region-map__summary">' . esc_html__( 'No stores yet.', 'easyregions-store-locator-maps' ) . '</p>';
        }

        $known = $geometry ? array_merge( array_column( $geometry['regions'], 'id' ), $geometry['offmap'] ) : [];
        $rows  = [];

        foreach ( $counts as $id => $count ) {
            // Stores tagged with an ID this data no longer has are left out.
            if ( in_array( (string) $id, $known, true ) ) {
                $rows[] = [ 'id' => (string) $id, 'name' => isset( $names[ $id ] ) ? (string) $names[ $id ] : (string) $id, 'count' => (int) $count ];
            }
        }

        usort( $rows, function ( $a, $b ) {
            return strnatcasecmp( remove_accents( $a['name'] ), remove_accents( $b['name'] ) );
        } );

        $html .= '<p class="wpsl-region-map__summary">' . esc_html( self::stores_text( array_sum( $counts ) ) ) . '</p>';
        $html .= '<ul class="wpsl-region-map__regions">';

        foreach ( $rows as $row ) {
            // Countries get their flag; states have none.
            $html .= '<li><a href="' . esc_url( self::url( $base, $instance, $row['id'] ) ) . '" data-region="' . esc_attr( $row['id'] ) . '">' . ( $flags ? self::flag( $row['id'] ) : '' ) . esc_html( $row['name'] ) . '</a>'
                . ' <span class="wpsl-region-map__count"><span aria-hidden="true">' . esc_html( number_format_i18n( $row['count'] ) ) . '</span>'
                . '<span class="wpsl-region-map__sr">' . esc_html( self::stores_text( $row['count'] ) ) . '</span></span></li>';
        }

        return $html . '</ul>';
    }

    /**
     * The panel for one region: its stores, PER_PAGE more at a time.
     *
     * @since  1.0.0
     * @param  string $title    The region's name.
     * @param  int    $total    How many stores it has; the cards shown are read a page at a time.
     * @param  array  $state    What the map shows, from resolve().
     * @param  array  $atts     The map's cleaned attributes.
     * @param  int    $instance The map's number on the page.
     * @param  int    $page     How far the list is shown, from 1.
     * @param  string $base     The page URL the links are built on.
     * @return string
     */
    private function store_panel( $title, $total, $state, $atts, $instance, $page, $base, $flag = '' ) {
        $html  = '<h2 class="wpsl-region-map__heading" tabindex="-1">' . $flag . esc_html( $title ) . '</h2>';
        $total = (int) $total;

        if ( ! $total ) {
            return $html . '<p class="wpsl-region-map__summary">' . esc_html__( 'No stores yet.', 'easyregions-store-locator-maps' ) . '</p>';
        }

        $page = max( 1, min( (int) $page, Rest_Controller::MAX_PAGE, (int) ceil( $total / Store_List::PER_PAGE ) ) );
        $end  = min( $total, $page * Store_List::PER_PAGE );

        // At most WINDOW cards, the last ones up to this page: a link to page 500 never renders 10,000.
        $start = max( 0, $end - self::WINDOW );
        $shown = $this->stores->slice( $state['level'], $state['list'], $atts['category'], $start, $end - $start );

        _prime_post_caches( $shown, false, true );

        if ( $start > 0 ) {
            /* translators: 1: first store shown, 2: last store shown, 3: number of stores */
            $summary = sprintf( __( 'Stores %1$s to %2$s of %3$s', 'easyregions-store-locator-maps' ), number_format_i18n( $start + 1 ), number_format_i18n( $end ), number_format_i18n( $total ) );
        } else {
            $summary = self::stores_text( $total );
        }

        $html .= '<p class="wpsl-region-map__summary">' . esc_html( $summary ) . '</p>';
        $html .= '<ul class="wpsl-region-map__stores">';

        foreach ( $shown as $id ) {
            $html .= $this->stores->entry( $id, $atts );
        }

        $html .= '</ul>';

        if ( $total > $end ) {
            $html .= $this->more_link( $base, $instance, $state['current'], $page + 1 );
        }

        return $html;
    }
}
