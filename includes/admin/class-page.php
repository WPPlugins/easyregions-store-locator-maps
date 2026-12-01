<?php
/**
 * The Region Maps admin page under Store Locator: a Status tab (tagging
 * progress, untagged stores, the data files) and a Settings tab.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Admin;

use WPSL\Region_Maps\Core\Plugin;
use WPSL\Region_Maps\Core\Settings;
use WPSL\Region_Maps\Frontend\Attributes;
use WPSL\Region_Maps\Frontend\Region_Groups;
use WPSL\Region_Maps\Frontend\Region_Urls;
use WPSL\Region_Maps\Frontend\Renderer;
use WPSL\Region_Maps\Frontend\Shortcode;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Page {

    /**
     * The page slug.
     *
     * @since 1.0.0
     * @var   string
     */
    const SLUG = 'wpsl_region_maps';

    /**
     * The capability WP Store Locator uses for its own admin pages.
     *
     * @since 1.0.0
     * @var   string
     */
    const CAPABILITY = 'manage_wpsl_settings';

    /**
     * Prefix of the transient that says the map data files passed their
     * checksums, for one version of the plugin and its data.
     *
     * @since 1.0.0
     * @var   string
     */
    const FILES_TRANSIENT = 'wpsl_region_files_';

    /**
     * How many stores the Status tab lists by name for each problem. The
     * rest are a click away in the filtered store list.
     *
     * @since 1.0.0
     * @var   int
     */
    const ISSUES_SHOWN = 5;

    /**
     * The markup icon() makes, for wp_kses() where an icon is printed.
     *
     * @since 1.0.0
     * @var   array
     */
    const ICON_HTML = [
        'span' => [ 'class' => true, 'aria-hidden' => true ],
        'svg'  => [ 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ],
        'path' => [ 'd' => true ],
    ];

    /**
     * How many countries ( or states ) "Where your stores are" names.
     *
     * @since 1.0.0
     * @var   int
     */
    const PLACES_SHOWN = 5;

    /**
     * How many rows a page of the full Where your stores are list has.
     *
     * @since 1.0.0
     * @var   int
     */
    const WHERE_PER_PAGE = 15;

    /**
     * The query argument that filters the store list by why stores have no
     * region: 'no_coordinates', 'outside' or 'waiting'.
     *
     * @since 1.0.0
     * @var   string
     */
    const ISSUE_ARG = 'wpsl_region_issue';

    /**
     * The booted engine.
     *
     * @since 1.0.0
     * @var   Plugin
     */
    private $plugin;

    /**
     * The page's hook suffix, from add_submenu_page().
     *
     * @since 1.0.0
     * @var   string
     */
    private $hook = '';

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
        add_action( 'admin_menu',                          [ $this, 'admin_menu' ] );
        add_action( 'admin_enqueue_scripts',               [ $this, 'enqueue' ] );
        add_action( 'admin_post_wpsl_region_maps_save',    [ $this, 'save' ] );
        add_action( 'admin_post_wpsl_region_create_page',  [ $this, 'create_page' ] );
        add_action( 'admin_notices',                       [ $this, 'tagging_notice' ] );
        add_action( 'admin_notices',                       [ $this, 'store_list_notice' ] );
        add_action( 'pre_get_posts',                       [ $this, 'filter_store_list' ] );
    }

    /**
     * Add the page under Store Locator.
     *
     * @since  1.0.0
     * @return void
     */
    public function admin_menu() {
        $this->hook = (string) add_submenu_page(
            'edit.php?post_type=wpsl_stores',
            __( 'Region Maps', 'easyregions-store-locator-maps' ),
            __( 'Region Maps', 'easyregions-store-locator-maps' ),
            self::CAPABILITY,
            self::SLUG,
            [ $this, 'render' ]
        );
    }

    /**
     * Load the page's stylesheet and copy button script, on this page only.
     *
     * @since  1.0.0
     * @param  string $hook_suffix The current admin page.
     * @return void
     */
    public function enqueue( $hook_suffix ) {
        wp_register_script( 'wpsl-region-admin-status', $this->plugin->url() . 'assets/js/admin-status.js', [], Plugin::VERSION, true );

        if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
            return;
        }

        wp_enqueue_style( 'wpsl-region-admin', $this->plugin->url() . 'assets/css/admin.css', [ 'dashicons' ], Plugin::VERSION );
        wp_enqueue_script( 'wpsl-region-admin-page', $this->plugin->url() . 'assets/js/admin-page.js', [], Plugin::VERSION, true );

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab routing.
        if ( isset( $_GET['tab'] ) && 'settings' === $_GET['tab'] ) {
            $this->enqueue_color_picker();
        }
    }

    /**
     * Load WP Store Locator's color picker, the one on its Appearance page,
     * for the Settings tab's color fields. It attaches itself to every
     * .wpsl-color-field. Without it they stay text fields that take a hex
     * color.
     *
     * @since  1.0.0
     * @return void
     */
    private function enqueue_color_picker() {
        if ( ! defined( 'WPSL_URL' ) ) {
            return;
        }

        $debug   = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG;
        $version = defined( 'WPSL_VERSION_NUM' ) ? WPSL_VERSION_NUM : Plugin::VERSION;

        // The handles WP Store Locator uses, so the picker never loads twice.
        wp_enqueue_style( 'wpsl-colorpicker', WPSL_URL . ( $debug ? 'assets/src/admin/css/colorpicker.css' : 'assets/dist/admin/css/colorpicker.min.css' ), [], $version );
        wp_enqueue_script( 'wpsl-color-picker', WPSL_URL . ( $debug ? 'assets/src/admin/js/modules/wpsl-color-picker.js' : 'assets/dist/admin/js/modules/wpsl-color-picker.min.js' ), [ 'jquery' ], $version, true );

        // The picker's two strings come from wpslL10n, which WP Store Locator only prints on its own screens.
        $strings = [
            'close'          => __( 'Close', 'easyregions-store-locator-maps' ),
            'restoreDefault' => __( 'Restore default', 'easyregions-store-locator-maps' ),
        ];

        wp_add_inline_script( 'wpsl-color-picker', 'window.wpslL10n = Object.assign( ' . wp_json_encode( $strings ) . ', window.wpslL10n || {} );', 'before' );
    }

    /**
     * The URL of a tab.
     *
     * @since  1.0.0
     * @param  string $tab  'status' or 'settings'.
     * @param  array  $args Extra query arguments.
     * @return string
     */
    public static function url( $tab = 'status', $args = [] ) {
        return add_query_arg( array_merge( [ 'post_type' => 'wpsl_stores', 'page' => self::SLUG, 'tab' => $tab ], $args ), admin_url( 'edit.php' ) );
    }

    /**
     * The store list, filtered to the stores without a region for one reason.
     *
     * @since  1.0.0
     * @param  string $issue 'no_coordinates', 'outside' or 'waiting'.
     * @return string
     */
    public static function issue_url( $issue ) {
        return add_query_arg( [ 'post_type' => 'wpsl_stores', self::ISSUE_ARG => $issue ], admin_url( 'edit.php' ) );
    }

    /**
     * Whether this request is for the Region Maps page.
     *
     * @since  1.0.0
     * @return bool
     */
    public function on_region_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing.
        return isset( $_GET['page'] ) && self::SLUG === sanitize_key( wp_unslash( $_GET['page'] ) );
    }

    /**
     * Render the page with WP Store Locator's header and tabs.
     *
     * @since  1.0.0
     * @return void
     */
    public function render() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return;
        }

        $tabs = [
            'status'   => __( 'Status', 'easyregions-store-locator-maps' ),
            'settings' => __( 'Settings', 'easyregions-store-locator-maps' ),
        ];

        if ( function_exists( 'wpsl_create_admin_page' ) ) {
            wpsl_create_admin_page( [
                'page_slug'        => self::SLUG,
                'tabs'             => $tabs,
                'default_tab'      => 'status',
                'content_callback' => [ $this, 'render_tab' ],
                'layout'           => 'default',
            ] );
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab routing.
        $tab = isset( $_GET['tab'] ) && 'settings' === $_GET['tab'] ? 'settings' : 'status';

        echo '<div class="wrap"><h1>' . esc_html__( 'Region Maps', 'easyregions-store-locator-maps' ) . '</h1>';
        $this->render_tab( $tab );
        echo '</div>';
    }

    /**
     * Render one tab.
     *
     * @since  1.0.0
     * @param  string $tab 'status' or 'settings'.
     * @return void
     */
    public function render_tab( $tab ) {
        if ( 'settings' === $tab ) {
            $this->render_settings();
        } else {
            $this->render_status();
        }
    }

    /**
     * Every store the map can show: published, without a password, as
     * Counts counts them. Drafts, pending, private and scheduled stores
     * aren't on the map, so they aren't counted here either. And why the
     * ones without a country have none.
     *
     * @since  1.0.0
     * @return array {
     *     @type int   $stores      Published stores without a password.
     *     @type int   $tagged      Of those, stores with a country.
     *     @type array $untagged    Store ID => 'no_coordinates', 'waiting' or 'outside', by ID.
     *     @type array $coordinates Store ID => [ lat, lng ] as saved, for the untagged stores that have them.
     * }
     */
    public function stores() {
        global $wpdb;

        $stores = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'wpsl_stores' AND post_status = 'publish' AND post_password = ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        // Only the stores without a country are loaded, with what says why: on most sites a handful, whatever the number of stores.
        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT p.ID AS id, MAX( lat.meta_value ) AS lat, MAX( lng.meta_value ) AS lng, MAX( t.meta_value ) AS tagged
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = 'wpsl_region_country' AND c.meta_value <> ''
            LEFT JOIN {$wpdb->postmeta} lat ON lat.post_id = p.ID AND lat.meta_key = 'wpsl_lat'
            LEFT JOIN {$wpdb->postmeta} lng ON lng.post_id = p.ID AND lng.meta_key = 'wpsl_lng'
            LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = 'wpsl_region_tagged'
            WHERE p.post_type = 'wpsl_stores' AND p.post_status = 'publish' AND p.post_password = '' AND c.meta_id IS NULL
            GROUP BY p.ID
            ORDER BY p.ID"
        );

        $state       = $this->plugin->queue()->state_key();
        $untagged    = [];
        $coordinates = [];

        foreach ( (array) $rows as $row ) {
            $id = (int) $row->id;

            if ( ! is_numeric( $row->lat ) || ! is_numeric( $row->lng ) ) {
                $untagged[ $id ] = 'no_coordinates';
                continue;
            }

            $untagged[ $id ]    = $state !== $row->tagged ? 'waiting' : 'outside';
            $coordinates[ $id ] = [ (string) $row->lat, (string) $row->lng ];
        }

        return [
            'stores'      => $stores,
            'tagged'      => max( 0, $stores - count( $untagged ) ),
            'untagged'    => $untagged,
            'coordinates' => $coordinates,
        ];
    }

    /**
     * The numbers the Status tab shows.
     *
     * @since  1.0.0
     * @return array {
     *     @type int      $stores        Published stores without a password.
     *     @type int      $tagged        Of those, stores with a country.
     *     @type array    $untagged      Store ID => 'no_coordinates', 'waiting' or 'outside', by ID.
     *     @type array    $coordinates   Store ID => [ lat, lng ], for the untagged stores that have them.
     *     @type int      $queued        Stores waiting in the queue.
     *     @type array    $file_problems File name => 'missing', 'size' or 'checksum'.
     * }
     */
    public function status() {
        return array_merge( $this->stores(), [
            'queued'        => count( $this->plugin->queue()->ids() ),
            'file_problems' => $this->file_problems(),
            'where'         => $this->where(),
        ] );
    }

    /**
     * The map data files that are missing or damaged.
     *
     * Every view checks that each file is there, with its size. Reading all
     * of them for their checksum ( about 15 MB ) is done once per version of
     * the plugin and its data, and again after a week.
     *
     * @since  1.0.0
     * @return array File name => 'missing', 'size' or 'checksum'.
     */
    public function file_problems() {
        $manifest = $this->plugin->manifest();
        $problems = $manifest->verify( $this->plugin->data_dir(), false );

        if ( $problems ) {
            return $problems;
        }

        $checked = self::FILES_TRANSIENT . md5( $manifest->data_version() . '|' . Plugin::VERSION );

        if ( get_transient( $checked ) ) {
            return [];
        }

        $problems = $manifest->verify( $this->plugin->data_dir() );

        if ( ! $problems ) {
            set_transient( $checked, 1, WEEK_IN_SECONDS );
        }

        return $problems;
    }

    /**
     * Where the stores on the map are: their countries, most stores first,
     * or the states of the one country when every store is in it.
     *
     * @since  1.0.0
     * @return array {
     *     @type string $country The one country when the places are its states, otherwise ''.
     *     @type array  $places  [ 'id' => ..., 'name' => ..., 'count' => ... ], most stores first.
     * }
     */
    public function where() {
        $renderer  = $this->plugin->renderer();
        $countries = $this->plugin->counts()->get( 'country', [] );
        $country   = 1 === count( $countries ) ? (string) key( $countries ) : '';
        $names     = $renderer->country_names();
        $counts    = $countries;

        if ( '' !== $country ) {
            $view   = $renderer->geometry( $country );
            $states = [];

            foreach ( $this->plugin->counts()->get( 'admin1', [] ) as $id => $count ) {
                if ( 0 === strpos( (string) $id, $country . '-' ) ) {
                    $states[ $id ] = $count;
                }
            }

            // Only worth it with a state map to name them, and more than one state.
            if ( $view && count( $states ) > 1 ) {
                $counts = $states;
                $names  = $view['names'];
            } else {
                $country = '';
            }
        }

        $places = [];

        foreach ( $counts as $id => $count ) {
            $places[] = [ 'id' => (string) $id, 'name' => isset( $names[ $id ] ) ? (string) $names[ $id ] : (string) $id, 'count' => (int) $count ];
        }

        usort( $places, function ( $a, $b ) {
            return $b['count'] <=> $a['count'] ?: strnatcasecmp( $a['name'], $b['name'] );
        } );

        return [ 'country' => '' !== $country && isset( $renderer->country_names()[ $country ] ) ? (string) $renderer->country_names()[ $country ] : '', 'places' => $places ];
    }

    /**
     * Render the Status tab.
     *
     * @since  1.0.0
     * @return void
     */
    public function render_status() {
        $this->render_status_data( $this->status() );
    }

    /**
     * Render the Status tab from the numbers status() returns: a summary
     * with the verdict, the stores that need attention grouped by reason,
     * then the map data and how to add the map.
     *
     * @since  1.0.0
     * @param  array $status What status() returns.
     * @return void
     */
    public function render_status_data( $status ) {
        $status = array_merge( [ 'coordinates' => [], 'where' => [ 'country' => '', 'places' => [] ] ], $status );
        $counts = array_merge( [ 'no_coordinates' => 0, 'waiting' => 0, 'outside' => 0 ], array_count_values( $status['untagged'] ) );

        echo '<div class="wpsl-region-status">';

        // Region pages are on, but their page is gone, unpublished or without its map.
        $settings = $this->plugin->settings()->get();

        if ( ! empty( $settings['region_pages'] ) && ! $this->plugin->region_urls()->active() ) {
            /* translators: %s: link to the Region pages settings */
            echo '<div class="notice notice-warning inline"><p>' . wp_kses( sprintf( __( 'Region pages are on, but their map page is not published, has no map or is the site\'s front page, or the site uses plain permalinks. The map uses ?wpsl_region= links until that changes, or you pick another page under %s.', 'easyregions-store-locator-maps' ), '<a href="' . esc_url( self::url( 'settings' ) . '#wpsl-region-pages' ) . '">' . esc_html__( 'Settings › Region pages', 'easyregions-store-locator-maps' ) . '</a>' ), [ 'a' => [ 'href' => [] ] ] ) . '</p></div>';
        }

        if ( ! $status['stores'] ) {
            $this->render_empty();
        } else {
            $this->render_summary( $status, $counts );
        }

        if ( $status['file_problems'] ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Some map data files are missing or damaged. Reinstall the plugin to restore them.', 'easyregions-store-locator-maps' ) . '</p><ul>';

            foreach ( $status['file_problems'] as $name => $problem ) {
                echo '<li><code>' . esc_html( $name ) . '</code>: ' . esc_html( 'missing' === $problem ? __( 'missing', 'easyregions-store-locator-maps' ) : __( 'damaged', 'easyregions-store-locator-maps' ) ) . '</li>';
            }

            echo '</ul></div>';
        }

        if ( $counts['no_coordinates'] || $counts['outside'] ) {
            echo '<h2 class="wpsl-region-heading">' . esc_html__( 'Needs attention', 'easyregions-store-locator-maps' ) . '</h2>';

            if ( $counts['no_coordinates'] ) {
                $this->render_issue( 'no_coordinates', $status, $counts['no_coordinates'] );
            }

            if ( $counts['outside'] ) {
                $this->render_issue( 'outside', $status, $counts['outside'] );
            }
        }

        echo '<div class="wpsl-region-row">';
        $this->render_where( $status );
        $this->render_add_map();
        echo '</div>';
        echo '</div>';
    }

    /**
     * The summary at the top: one verdict, a bar split by reason and its
     * legend. While stores wait in the queue it is the tagging progress
     * too: admin-status.js runs the batches and moves the bar.
     *
     * @since  1.0.0
     * @param  array $status What status() returns.
     * @param  array $counts Untagged stores per reason.
     * @return void
     */
    private function render_summary( $status, $counts ) {
        $stores = (int) $status['stores'];
        $issues = $counts['no_coordinates'] + $counts['outside'];

        if ( $status['queued'] ) {
            $state = 'tagging';
        } elseif ( $status['file_problems'] ) {
            $state = 'error';
        } elseif ( $issues ) {
            $state = 'warning';
        } elseif ( $counts['waiting'] ) {
            $state = 'waiting';
        } else {
            $state = 'success';
        }

        // Plain text here: everything is escaped where it is printed, below.
        $sentences = [];

        if ( 'tagging' === $state ) {
            $config    = $this->tagging_config();
            $heading   = __( 'Tagging your stores with their country and state', 'easyregions-store-locator-maps' );
            $remaining = sprintf( $config['remaining'], number_format_i18n( $status['queued'] ) );

            $this->enqueue_tagging_script( $config );
        } elseif ( 'error' === $state ) {
            $heading     = __( 'Some regions can\'t be shown', 'easyregions-store-locator-maps' );
            $sentences[] = __( 'Map data files are missing or damaged, so stores in those regions won\'t appear on the map.', 'easyregions-store-locator-maps' );
        } elseif ( 'warning' === $state ) {
            /* translators: 1: number of stores on the map, 2: number of stores */
            $heading = sprintf( __( '%1$s of %2$s stores are on the map', 'easyregions-store-locator-maps' ), number_format_i18n( $status['tagged'] ), number_format_i18n( $stores ) );
            /* translators: %s: number of stores */
            $sentences[] = sprintf( _n( '%s store needs attention. See below.', '%s stores need attention. See below.', $issues, 'easyregions-store-locator-maps' ), number_format_i18n( $issues ) );
        } elseif ( 'waiting' === $state ) {
            /* translators: 1: number of stores on the map, 2: number of stores */
            $heading = sprintf( __( '%1$s of %2$s stores are on the map', 'easyregions-store-locator-maps' ), number_format_i18n( $status['tagged'] ), number_format_i18n( $stores ) );
        } else {
            /* translators: %s: number of stores */
            $heading     = sprintf( _n( 'Your %s store is on the map', 'All %s stores are on the map', $stores, 'easyregions-store-locator-maps' ), number_format_i18n( $stores ) );
            $sentences[] = __( 'Every store is tagged with its country and state.', 'easyregions-store-locator-maps' );
        }

        // Stores can wait outside the queue for a while: the hourly sweep queues them.
        if ( 'tagging' !== $state && $counts['waiting'] ) {
            /* translators: %s: number of stores */
            $sentences[] = sprintf( _n( '%s store is waiting to be tagged.', '%s stores are waiting to be tagged.', $counts['waiting'], 'easyregions-store-locator-maps' ), number_format_i18n( $counts['waiting'] ) );
        }

        $segments = [
            'tagged'         => [ (int) $status['tagged'], __( 'on the map', 'easyregions-store-locator-maps' ) ],
            'waiting'        => [ $counts['waiting'], __( 'waiting to be tagged', 'easyregions-store-locator-maps' ) ],
            'no_coordinates' => [ $counts['no_coordinates'], __( 'without coordinates', 'easyregions-store-locator-maps' ) ],
            'outside'        => [ $counts['outside'], __( 'outside every region', 'easyregions-store-locator-maps' ) ],
        ];

        $label = [];

        foreach ( $segments as $segment ) {
            if ( $segment[0] ) {
                $label[] = number_format_i18n( $segment[0] ) . ' ' . $segment[1];
            }
        }

        echo '<section class="postbox wpsl-region-summary wpsl-region-summary-' . esc_attr( $state ) . '"';

        // While stores wait in the queue, admin-status.js runs the batches from here.
        if ( 'tagging' === $state ) {
            echo ' id="wpsl-region-tagging" data-nonce="' . esc_attr( wp_create_nonce( 'wpsl_region_tag_now' ) ) . '" data-remaining="' . esc_attr( (int) $status['queued'] ) . '" data-total="' . esc_attr( $stores ) . '"';
        }

        echo '>';
        echo '<div class="inside">';
        echo '<div class="wpsl-region-summary-head">' . wp_kses( self::icon( 'map', 'wpsl-region-summary-icon' ), self::ICON_HTML );
        echo '<div><h2>' . esc_html( $heading ) . '</h2><p>';

        if ( 'tagging' === $state ) {
            echo '<span id="wpsl-region-tagging-text">' . esc_html( $remaining ) . '</span> ';
            echo '<button type="button" class="button-link" id="wpsl-region-tag-retry" hidden>' . esc_html__( 'Try again', 'easyregions-store-locator-maps' ) . '</button>';
        } else {
            echo esc_html( implode( ' ', $sentences ) );
        }

        echo '</p></div></div>';
        echo '<div class="wpsl-region-bar" role="img" aria-label="' . esc_attr( implode( ', ', $label ) ) . '">';

        foreach ( $segments as $key => $segment ) {
            echo '<span class="wpsl-region-' . esc_attr( str_replace( '_', '-', $key ) ) . '" data-segment="' . esc_attr( $key ) . '" data-count="' . esc_attr( (int) $segment[0] ) . '" style="width:' . esc_attr( $this->percent( $segment[0], $stores ) ) . '%"></span>';
        }

        echo '</div>';
        echo '<ul class="wpsl-region-legend">';

        foreach ( $segments as $key => $segment ) {
            if ( $segment[0] ) {
                echo '<li><span class="wpsl-region-dot wpsl-region-' . esc_attr( str_replace( '_', '-', $key ) ) . '"></span><strong>' . esc_html( number_format_i18n( $segment[0] ) ) . '</strong> ' . esc_html( $segment[1] ) . '</li>';
            }
        }

        echo '</ul>';
        echo '</div></section>';
    }

    /**
     * An icon in a tinted circle with a ring, like the tiles on WP Store
     * Locator's Home page. Its colors come from the class.
     *
     * @since  1.0.0
     * @param  string $name  'map' or 'alert'.
     * @param  string $class The circle's class.
     * @return string
     */
    private static function icon( $name, $class ) {
        $paths = [
            'map'   => '<path d="M14.1 5.6a2 2 0 0 0 1.8 0l3.7-1.9A1 1 0 0 1 21 4.6v12.8a1 1 0 0 1-.6.9l-4.5 2.3a2 2 0 0 1-1.8 0l-4.2-2.1a2 2 0 0 0-1.8 0l-3.7 1.9A1 1 0 0 1 3 19.4V6.6a1 1 0 0 1 .6-.9l4.5-2.3a2 2 0 0 1 1.8 0z"/><path d="M15 5.8v15"/><path d="M9 3.2v15"/>',
            'alert' => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        ];

        return '<span class="wpsl-region-icon ' . esc_attr( $class ) . '" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $paths[ $name ] . '</svg></span>';
    }

    /**
     * A share of the stores, as a CSS width.
     *
     * @since  1.0.0
     * @param  int $part  Stores in this part.
     * @param  int $total Every store.
     * @return string
     */
    private function percent( $part, $total ) {
        return $total ? (string) round( $part / $total * 100, 3 ) : '0';
    }

    /**
     * The summary's place when there are no stores yet.
     *
     * @since  1.0.0
     * @return void
     */
    private function render_empty() {
        echo '<section class="postbox wpsl-region-empty"><div class="inside">';
        echo '<h2>' . esc_html__( 'No stores yet', 'easyregions-store-locator-maps' ) . '</h2>';
        echo '<p>' . esc_html__( 'Add your stores and they are automatically tagged with their country and state, ready for the map.', 'easyregions-store-locator-maps' ) . '</p>';
        echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'post-new.php?post_type=wpsl_stores' ) ) . '">' . esc_html__( 'Add a store', 'easyregions-store-locator-maps' ) . '</a></p>';
        echo '</div></section>';
    }

    /**
     * One group of stores without a region: why, how to fix it, the first
     * few stores and a link to all of them in the store list.
     *
     * @since  1.0.0
     * @param  string $issue  'no_coordinates' or 'outside'.
     * @param  array  $status What status() returns.
     * @param  int    $count  How many stores have this problem.
     * @return void
     */
    private function render_issue( $issue, $status, $count ) {
        $texts = [
            'no_coordinates' => [
                __( 'Without coordinates', 'easyregions-store-locator-maps' ),
                __( 'These stores have no latitude and longitude, so they can\'t be placed in a region.', 'easyregions-store-locator-maps' ),
                __( 'Open the store and save it with a full address, so it is geocoded.', 'easyregions-store-locator-maps' ),
            ],
            'outside'        => [
                __( 'Outside every region', 'easyregions-store-locator-maps' ),
                __( 'Their coordinates are outside every country with a map. Usually that\'s a typo, 0, 0, or latitude and longitude swapped.', 'easyregions-store-locator-maps' ),
                __( 'Open the store and drag its marker to the right spot.', 'easyregions-store-locator-maps' ),
            ],
        ];

        $ids = array_keys( array_filter( $status['untagged'], function ( $reason ) use ( $issue ) {
            return $reason === $issue;
        } ) );

        echo '<section class="postbox wpsl-region-issue wpsl-region-issue-' . esc_attr( str_replace( '_', '-', $issue ) ) . '">';
        echo '<h3><span>' . wp_kses( self::icon( 'alert', 'wpsl-region-issue-icon' ), self::ICON_HTML ) . esc_html( $texts[ $issue ][0] ) . ' <span class="wpsl-region-count">' . esc_html( number_format_i18n( $count ) ) . '</span></span></h3>';
        echo '<div class="inside">';
        echo '<p class="wpsl-region-why">' . esc_html( $texts[ $issue ][1] ) . '</p>';
        echo '<p class="wpsl-region-fix"><strong>' . esc_html__( 'Fix:', 'easyregions-store-locator-maps' ) . '</strong> ' . esc_html( $texts[ $issue ][2] ) . '</p>';
        echo '<table class="wpsl-region-issue-table"><thead><tr>';
        echo '<th scope="col">' . esc_html__( 'Store', 'easyregions-store-locator-maps' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Address', 'easyregions-store-locator-maps' ) . '</th>';

        if ( 'outside' === $issue ) {
            echo '<th scope="col">' . esc_html__( 'Coordinates', 'easyregions-store-locator-maps' ) . '</th>';
        }

        echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'easyregions-store-locator-maps' ) . '</span></th></tr></thead><tbody>';

        foreach ( array_slice( $ids, 0, self::ISSUES_SHOWN ) as $id ) {
            $title   = get_the_title( $id );
            $edit    = (string) get_edit_post_link( $id );
            $address = $this->address( $id );

            echo '<tr><td><a class="wpsl-region-row-link" href="' . esc_url( $edit ) . '">' . esc_html( '' !== $title ? $title : '#' . $id ) . '</a></td>';
            echo '<td>' . ( '' !== $address ? esc_html( $address ) : '<span class="wpsl-region-missing">' . esc_html__( 'No address', 'easyregions-store-locator-maps' ) . '</span>' ) . '</td>';

            if ( 'outside' === $issue ) {
                $coordinates = isset( $status['coordinates'][ $id ] ) ? $status['coordinates'][ $id ] : [ '', '' ];
                $hint        = $this->coordinates_hint( $coordinates[0], $coordinates[1] );

                echo '<td><code>' . esc_html( $coordinates[0] . ', ' . $coordinates[1] ) . '</code>';

                if ( '' !== $hint ) {
                    echo '<br><span class="wpsl-region-hint">' . esc_html( $hint ) . '</span>';
                }

                echo '</td>';
            }

            echo '<td class="wpsl-region-actions"><a class="button button-small" href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'easyregions-store-locator-maps' ) . '</a></td></tr>';
        }

        echo '</tbody></table>';
        /* translators: %s: number of stores */
        echo '<p class="wpsl-region-view-all"><a class="button button-primary" href="' . esc_url( self::issue_url( $issue ) ) . '">' . esc_html( sprintf( _n( 'View %s store in the store list', 'View all %s in the store list', $count, 'easyregions-store-locator-maps' ), number_format_i18n( $count ) ) ) . '</a></p>';
        echo '</div></section>';
    }

    /**
     * A store's address on one line.
     *
     * @since  1.0.0
     * @param  int $id Store ID.
     * @return string
     */
    private function address( $id ) {
        $parts = [];

        foreach ( [ 'wpsl_address', 'wpsl_city', 'wpsl_state', 'wpsl_country' ] as $key ) {
            $value = trim( (string) get_post_meta( $id, $key, true ) );

            if ( '' !== $value ) {
                $parts[] = $value;
            }
        }

        return implode( ', ', $parts );
    }

    /**
     * Why coordinates outside every region are likely wrong, when it can
     * tell: 0, 0, out of range, or a country when latitude and longitude
     * swap places.
     *
     * @since  1.0.0
     * @param  string $lat Latitude as saved.
     * @param  string $lng Longitude as saved.
     * @return string The hint, or ''.
     */
    public function coordinates_hint( $lat, $lng ) {
        if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
            return '';
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        if ( 0.0 === $lat && 0.0 === $lng ) {
            return __( 'The coordinates are 0, 0', 'easyregions-store-locator-maps' );
        }

        if ( abs( $lat ) > 90 || abs( $lng ) > 180 ) {
            return __( 'The coordinates are out of range', 'easyregions-store-locator-maps' );
        }

        $world = $this->plugin->packs()->get( 'world', 'lookup' );

        // Swapped, the latitude is the longitude: find() takes lng, lat.
        if ( abs( $lng ) <= 90 && $world && isset( $world['country'] ) && '' !== $this->plugin->tagger()->find( $world['country'], $lat, $lng ) ) {
            return __( 'Latitude and longitude look swapped', 'easyregions-store-locator-maps' );
        }

        return '';
    }

    /**
     * One row of Where your stores are: the flag of a country, its name ( in
     * full on hover, where the column cuts it off ), a bar and the count.
     *
     * @since  1.0.0
     * @param  array $place [ 'id' => ..., 'name' => ..., 'count' => ... ].
     * @param  int   $most  The highest count, the full bar.
     * @return string
     */
    private function where_row( $place, $most ) {
        $flag = isset( $place['id'] ) ? \WPSL\Region_Maps\Frontend\Flags::url( $place['id'] ) : '';
        $html = '<li data-name="' . esc_attr( function_exists( 'mb_strtolower' ) ? mb_strtolower( $place['name'] ) : strtolower( $place['name'] ) ) . '"><span class="wpsl-region-where-name" title="' . esc_attr( $place['name'] ) . '">';

        // Countries get their flag; the regions of one country have none. Its name is right beside it, so it has no alt text.
        if ( '' !== $flag ) {
            $html .= '<img class="wpsl-region-where-flag" src="' . esc_url( $flag ) . '" alt="" width="16" height="16" loading="lazy">';
        }

        $html .= esc_html( $place['name'] ) . '</span>';
        $html .= '<span class="wpsl-region-where-bar" aria-hidden="true"><span style="width:' . esc_attr( $this->percent( $place['count'], $most ) ) . '%"></span></span>';
        /* translators: %s: number of stores */
        $html .= '<span class="wpsl-region-where-count"><span aria-hidden="true">' . esc_html( number_format_i18n( $place['count'] ) ) . '</span><span class="screen-reader-text">' . esc_html( sprintf( _n( '%s store', '%s stores', $place['count'], 'easyregions-store-locator-maps' ), number_format_i18n( $place['count'] ) ) ) . '</span></span></li>';

        return $html;
    }

    /**
     * The dialog behind "and 152 more": every country ( or region ), with a
     * search field and pages of PER_PAGE rows. admin-page.js runs it; the
     * rows are all in the page, so it needs no requests.
     *
     * @since  1.0.0
     * @param  array  $places  All places, most stores first.
     * @param  int    $most    The highest count, the full bar.
     * @param  string $intro   The box's intro line, "In 157 countries.".
     * @param  bool   $regions Whether the places are the regions of one country.
     * @return void
     */
    private function render_where_dialog( $places, $most, $intro, $regions ) {
        /* translators: 1: first row shown, 2: last row shown, 3: number of rows */
        $range = __( '%1$s–%2$s of %3$s', 'easyregions-store-locator-maps' );

        echo '<dialog id="wpsl-region-where-dialog" class="wpsl-region-where-dialog" aria-labelledby="wpsl-region-where-dialog-title" data-per-page="' . (int) self::WHERE_PER_PAGE . '" data-range="' . esc_attr( $range ) . '">';
        echo '<div class="wpsl-region-where-dialog-head"><h2 id="wpsl-region-where-dialog-title">' . esc_html__( 'Where your stores are', 'easyregions-store-locator-maps' ) . '</h2>';
        echo '<button type="button" class="wpsl-close-cross wpsl-region-where-close" aria-label="' . esc_attr__( 'Close', 'easyregions-store-locator-maps' ) . '"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"></path></svg></button></div>';
        echo '<div class="wpsl-region-where-dialog-body">';
        echo '<p class="wpsl-region-where-intro">' . esc_html( $intro ) . '</p>';
        echo '<p class="wpsl-region-where-search"><label class="screen-reader-text" for="wpsl-region-where-search">' . esc_html( $regions ? __( 'Search regions', 'easyregions-store-locator-maps' ) : __( 'Search countries', 'easyregions-store-locator-maps' ) ) . '</label>';
        echo '<input type="search" id="wpsl-region-where-search" placeholder="' . esc_attr( $regions ? __( 'Search regions', 'easyregions-store-locator-maps' ) : __( 'Search countries', 'easyregions-store-locator-maps' ) ) . '" autocomplete="off"></p>';
        echo '<ol class="wpsl-region-where-list">';

        foreach ( $places as $place ) {
            echo $this->where_row( $place, $most ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in where_row().
        }

        echo '</ol>';
        echo '<p class="wpsl-region-where-none" hidden>' . esc_html__( 'Nothing matches.', 'easyregions-store-locator-maps' ) . '</p>';
        echo '</div>';
        echo '<div class="wpsl-region-where-pages"><button type="button" class="button wpsl-region-where-prev">' . esc_html__( 'Previous', 'easyregions-store-locator-maps' ) . '</button>';
        echo '<span class="wpsl-region-where-range" aria-live="polite"></span>';
        echo '<button type="button" class="button wpsl-region-where-next">' . esc_html__( 'Next', 'easyregions-store-locator-maps' ) . '</button></div>';
        echo '</dialog>';
    }

    /**
     * The Where your stores are box: the countries with the most stores on
     * the map, or the states of the one country they are all in, each with
     * a bar in the green of the stores on the map.
     *
     * @since  1.0.0
     * @param  array $status What status() returns.
     * @return void
     */
    private function render_where( $status ) {
        $places = $status['where']['places'];
        $shown  = array_slice( $places, 0, self::PLACES_SHOWN );
        $most   = $shown ? max( 1, $shown[0]['count'] ) : 1;

        echo '<section class="postbox wpsl-region-where"><h3><span>' . esc_html__( 'Where your stores are', 'easyregions-store-locator-maps' ) . '</span></h3><div class="inside">';

        if ( ! $places ) {
            echo '<p class="wpsl-region-where-intro">' . esc_html__( 'No stores are on the map yet.', 'easyregions-store-locator-maps' ) . '</p>';
            $sample = new Sample_Data( $this->plugin );
            $total  = count( $sample->stores() );

            if ( $total && ! $sample->ids() && $sample->allowed( 'wpsl_region_sample_add' ) ) {
                $this->sample_form( 'add', $total, 'status', 'button', __( 'Try it with sample stores', 'easyregions-store-locator-maps' ) );
            }

            echo '</div></section>';
            return;
        }

        if ( '' !== $status['where']['country'] ) {
            /* translators: 1: country name, 2: number of states or provinces */
            $intro = sprintf( _n( 'All in %1$s, in %2$s region.', 'All in %1$s, in %2$s regions.', count( $places ), 'easyregions-store-locator-maps' ), $status['where']['country'], number_format_i18n( count( $places ) ) );
        } else {
            /* translators: %s: number of countries */
            $intro = sprintf( _n( 'In %s country.', 'In %s countries.', count( $places ), 'easyregions-store-locator-maps' ), number_format_i18n( count( $places ) ) );
        }

        echo '<p class="wpsl-region-where-intro">' . esc_html( $intro ) . '</p>';
        echo '<ol class="wpsl-region-where-list">';

        foreach ( $shown as $place ) {
            echo $this->where_row( $place, $most ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in where_row().
        }

        echo '</ol>';

        if ( count( $places ) > count( $shown ) ) {
            $more = count( $places ) - count( $shown );

            /* translators: %s: number of countries or regions */
            echo '<p class="wpsl-region-where-more"><button type="button" class="button-link wpsl-region-where-open" aria-haspopup="dialog" aria-controls="wpsl-region-where-dialog">' . esc_html( sprintf( _n( 'and %s more', 'and %s more', $more, 'easyregions-store-locator-maps' ), number_format_i18n( $more ) ) ) . '</button></p>';
            $this->render_where_dialog( $places, $most, $intro, '' !== $status['where']['country'] );
        }

        echo '</div></section>';
    }

    /**
     * The Add the map box: where the map starts, the shortcode for that,
     * and a button that makes a page with it.
     *
     * @since  1.0.0
     * @return void
     */
    private function render_add_map() {
        $countries = $this->plugin->renderer()->country_names();

        uasort( $countries, 'strnatcasecmp' );

        echo '<section class="postbox wpsl-region-add"><h3><span>' . esc_html__( 'Add the map', 'easyregions-store-locator-maps' ) . '</span></h3><div class="inside">';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="wpsl_region_create_page">';
        wp_nonce_field( 'wpsl_region_create_page' );

        // Where the map starts; admin-page.js puts it in the shortcode.
        echo '<p class="wpsl-region-start"><label for="wpsl-region-start">' . esc_html__( 'Start the map at', 'easyregions-store-locator-maps' ) . '</label>';
        echo '<select id="wpsl-region-start" name="region">';
        echo '<option value="auto">' . esc_html__( 'Where your stores are (automatic)', 'easyregions-store-locator-maps' ) . '</option>';
        echo '<option value="world">' . esc_html__( 'The world', 'easyregions-store-locator-maps' ) . '</option>';
        echo '<optgroup label="' . esc_attr__( 'Continents', 'easyregions-store-locator-maps' ) . '">';

        foreach ( Region_Groups::COUNTRIES as $group => $members ) {
            echo '<option value="' . esc_attr( $group ) . '">' . esc_html( Region_Groups::name( $group ) ) . '</option>';
        }

        echo '</optgroup><optgroup label="' . esc_attr__( 'Countries', 'easyregions-store-locator-maps' ) . '">';

        foreach ( $countries as $id => $name ) {
            if ( ! in_array( $id, Renderer::HIDDEN_COUNTRIES, true ) ) {
                echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $name ) . '</option>';
            }
        }

        echo '</optgroup></select></p>';

        echo '<p>' . esc_html__( 'Add the Region Map block to a page, or this shortcode:', 'easyregions-store-locator-maps' ) . '</p>';
        echo '<p class="wpsl-region-shortcode"><label class="screen-reader-text" for="wpsl-region-shortcode">' . esc_html__( 'Region map shortcode', 'easyregions-store-locator-maps' ) . '</label>';
        echo '<input type="text" id="wpsl-region-shortcode" value="[' . esc_attr( Shortcode::TAG ) . ']" data-tag="' . esc_attr( Shortcode::TAG ) . '" readonly> ';
        echo '<button type="button" class="button wpsl-region-copy" data-target="wpsl-region-shortcode" data-copied="' . esc_attr__( 'Copied', 'easyregions-store-locator-maps' ) . '">' . esc_html__( 'Copy', 'easyregions-store-locator-maps' ) . '</button></p>';

        if ( current_user_can( 'edit_pages' ) ) {
            echo '<p class="wpsl-region-create"><button type="submit" class="button">' . esc_html__( 'Create a page with this map', 'easyregions-store-locator-maps' ) . '</button></p>';
        }

        echo '</form></div></section>';
    }

    /**
     * The Create a page button: a draft page with the Region Map block,
     * starting where the box's dropdown said, opened in the editor.
     *
     * @since  1.0.0
     * @return void
     */
    public function create_page() {
        if ( ! current_user_can( self::CAPABILITY ) || ! current_user_can( 'edit_pages' ) ) {
            wp_die( esc_html__( 'You are not allowed to create pages.', 'easyregions-store-locator-maps' ), 403 );
        }

        check_admin_referer( 'wpsl_region_create_page' );

        $region = isset( $_POST['region'] ) ? Attributes::sanitize( [ 'region' => sanitize_text_field( wp_unslash( $_POST['region'] ) ) ] )['region'] : 'auto';
        $block  = 'auto' === $region ? '<!-- wp:wpsl/region-map /-->' : '<!-- wp:wpsl/region-map ' . wp_json_encode( [ 'region' => $region ] ) . ' /-->';

        $id = wp_insert_post( [
            'post_type'    => 'page',
            'post_status'  => 'draft',
            'post_title'   => __( 'Store map', 'easyregions-store-locator-maps' ),
            'post_content' => $block,
        ], true );

        if ( is_wp_error( $id ) || ! $id ) {
            wp_die( esc_html__( 'The page could not be created.', 'easyregions-store-locator-maps' ) );
        }

        wp_safe_redirect( (string) get_edit_post_link( $id, 'raw' ) );
        exit;
    }

    /**
     * The reason in the store list's query, or ''.
     *
     * @since  1.0.0
     * @return string 'no_coordinates', 'outside', 'waiting' or ''.
     */
    public function current_issue() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
        $issue = isset( $_GET[ self::ISSUE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::ISSUE_ARG ] ) ) : '';

        return in_array( $issue, [ 'no_coordinates', 'outside', 'waiting' ], true ) ? $issue : '';
    }

    /**
     * Show only the stores without a region for one reason in the store
     * list, when its URL asks for that. The reasons come from stores(), so
     * the list matches the Status tab exactly.
     *
     * @since  1.0.0
     * @param  \WP_Query $query The query.
     * @return void
     */
    public function filter_store_list( $query ) {
        if ( ! is_admin() || ! $query->is_main_query() || 'wpsl_stores' !== $query->get( 'post_type' ) ) {
            return;
        }

        $issue = $this->current_issue();

        if ( '' === $issue || ! current_user_can( self::CAPABILITY ) ) {
            return;
        }

        $ids = array_keys( array_filter( $this->stores()['untagged'], function ( $reason ) use ( $issue ) {
            return $reason === $issue;
        } ) );

        $query->set( 'post__in', $ids ? $ids : [ 0 ] );
    }

    /**
     * Above the filtered store list: what it shows, and the way back.
     *
     * @since  1.0.0
     * @return void
     */
    public function store_list_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $issue  = $this->current_issue();

        if ( ! $screen || 'edit-wpsl_stores' !== $screen->id || '' === $issue || ! current_user_can( self::CAPABILITY ) ) {
            return;
        }

        $labels = [
            'no_coordinates' => __( 'Showing the stores without coordinates.', 'easyregions-store-locator-maps' ),
            'outside'        => __( 'Showing the stores outside every region.', 'easyregions-store-locator-maps' ),
            'waiting'        => __( 'Showing the stores waiting to be tagged.', 'easyregions-store-locator-maps' ),
        ];

        echo '<div class="notice notice-info"><p>' . esc_html( $labels[ $issue ] ) . ' ';
        echo '<a href="' . esc_url( admin_url( 'edit.php?post_type=wpsl_stores' ) ) . '">' . esc_html__( 'Show all stores', 'easyregions-store-locator-maps' ) . '</a> | ';
        echo '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to Region Maps', 'easyregions-store-locator-maps' ) . '</a></p></div>';
    }

    /**
     * The notice on every admin screen while stores wait to be tagged. Its
     * script runs the batches, so tagging doesn't wait for WP-Cron, which
     * some sites run late or never. Printed in the footer. Not on the
     * Region Maps page: its summary shows the progress there.
     *
     * @since  1.0.0
     * @return void
     */
    public function tagging_notice() {
        if ( ! current_user_can( self::CAPABILITY ) || $this->on_region_page() ) {
            return;
        }

        $queued = count( $this->plugin->queue()->ids( false ) );

        if ( ! $queued ) {
            return;
        }

        $config = $this->tagging_config();

        echo '<div class="notice notice-info" id="wpsl-region-tagging" data-nonce="' . esc_attr( wp_create_nonce( 'wpsl_region_tag_now' ) ) . '" data-remaining="' . (int) $queued . '"><p>';
        echo '<span id="wpsl-region-tagging-text">' . esc_html( sprintf( $config['remaining'], number_format_i18n( $queued ) ) ) . '</span> ';
        echo '<button type="button" class="button-link" id="wpsl-region-tag-retry" hidden>' . esc_html__( 'Try again', 'easyregions-store-locator-maps' ) . '</button>';
        echo '</p></div>';

        $this->enqueue_tagging_script( $config );
    }

    /**
     * Enqueue the tagging script with its configuration.
     *
     * @since  1.0.0
     * @param  array $config From tagging_config().
     * @return void
     */
    private function enqueue_tagging_script( $config ) {
        wp_enqueue_script( 'wpsl-region-admin-status', $this->plugin->url() . 'assets/js/admin-status.js', [], Plugin::VERSION, true );
        wp_scripts()->add_data( 'wpsl-region-admin-status', 'before', [] );
        wp_add_inline_script( 'wpsl-region-admin-status', 'window.wpslRegionAdmin = ' . wp_json_encode( $config ) . ';', 'before' );
    }

    /**
     * What the tagging script gets: its strings, and whether the page
     * reloads at the end (the Region Maps page, for its new numbers). On
     * that page the strings are shorter: the summary's heading says what
     * is going on.
     *
     * @since  1.0.0
     * @return array
     */
    public function tagging_config() {
        $on_page = $this->on_region_page();

        if ( $on_page ) {
            return [
                'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
                /* translators: %s: number of stores */
                'remaining' => __( '%s left.', 'easyregions-store-locator-maps' ),
                'done'      => __( 'All stores are tagged.', 'easyregions-store-locator-maps' ),
                /* translators: %s: number of stores */
                'failed'    => __( 'Tagging stopped with %s left.', 'easyregions-store-locator-maps' ),
                'reload'    => true,
            ];
        }

        return [
            'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
            /* translators: %s: number of stores */
            'remaining' => __( 'EasyRegions is tagging your stores with their country and state: %s left.', 'easyregions-store-locator-maps' ),
            'done'      => __( 'EasyRegions has tagged all your stores. They are on the map now.', 'easyregions-store-locator-maps' ),
            /* translators: %s: number of stores */
            'failed'    => __( 'EasyRegions stopped tagging your stores: %s left.', 'easyregions-store-locator-maps' ),
            'reload'    => false,
        ];
    }

    /**
     * Render the Settings tab: one box like a section of WP Store Locator's
     * Settings page, with its color picker for the colors.
     *
     * @since  1.0.0
     * @return void
     */
    public function render_settings() {
        $settings = $this->plugin->settings()->get();
        $defaults = $this->plugin->settings()->defaults();

        $colors = [
            'base_color'          => __( 'Region color', 'easyregions-store-locator-maps' ),
            'empty_color'         => __( 'Color of regions without stores', 'easyregions-store-locator-maps' ),
            'active_color'        => __( 'Color of the selected region', 'easyregions-store-locator-maps' ),
            'active_border_color' => __( 'Border of the selected region', 'easyregions-store-locator-maps' ),
        ];

        $sections = $this->sections();

        // The nav and sections of WP Store Locator's Settings page, so its styles and look apply.
        echo '<div class="wpsl-settings-grid wpsl-region-settings">';
        echo '<nav id="wpsl-nav"><ul>';

        foreach ( $sections as $key => $section ) {
            echo '<li id="wpsl-nav-region-' . esc_attr( $key ) . '"' . ( 'appearance' === $key ? ' class="wpsl-active-nav-item"' : '' ) . '>';
            echo '<a href="#wpsl-region-' . esc_attr( $key ) . '"><span class="' . esc_attr( $section['icon'] ) . '">' . esc_html( $section['title'] ) . '</span></a></li>';
        }

        echo '</ul></nav>';
        echo '<div id="wpsl-settings-content">';
        echo '<form id="wpsl-settings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';

        // As settings_errors() prints it on WP Store Locator's Settings page: beside the nav, dismissible.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice.
        if ( isset( $_GET['updated'] ) ) {
            echo '<div id="setting-error-settings_updated" class="notice notice-success settings-error is-dismissible"><p><strong>' . esc_html__( 'Settings saved.', 'easyregions-store-locator-maps' ) . '</strong></p></div>';
        }
        echo '<input type="hidden" name="action" value="wpsl_region_maps_save">';
        echo '<input type="hidden" name="wpsl_region_section" id="wpsl-region-section" value="appearance">';
        wp_nonce_field( 'wpsl_region_maps_save' );

        // Appearance: how the map looks.
        echo '<section id="wpsl-region-appearance" class="postbox active"><h3><span>' . esc_html( $sections['appearance']['title'] ) . '</span></h3>';
        echo '<div class="inside wpsl-force-flex-container">';

        foreach ( $colors as $key => $label ) {
            $id = 'wpsl-region-' . str_replace( '_', '-', $key );
            echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
            echo '<input type="text" class="wpsl-color-field" id="' . esc_attr( $id ) . '" name="wpsl_region_maps[' . esc_attr( $key ) . ']" value="' . esc_attr( $settings[ $key ] ) . '" data-default="' . esc_attr( $defaults[ $key ] ) . '" data-picker-position="below" maxlength="7" spellcheck="false"></p>';
        }

        // A slider like the font sizes on WP Store Locator's Appearance page; admin-page.js keeps the number beside it current.
        /* translators: %d: border width in pixels */
        $px = __( '%d px', 'easyregions-store-locator-maps' );

        echo '<p><label for="wpsl-region-active-border-width">' . esc_html__( 'Border thickness of the selected region', 'easyregions-store-locator-maps' ) . '</label>';
        echo '<input type="range" class="wpsl-region-slider" id="wpsl-region-active-border-width" name="wpsl_region_maps[active_border_width]" min="' . (int) Settings::BORDER_WIDTHS[0] . '" max="' . (int) Settings::BORDER_WIDTHS[1] . '" step="1" value="' . (int) $settings['active_border_width'] . '" data-unit="' . esc_attr( $px ) . '">';
        echo '<span class="wpsl-region-slider-value">' . esc_html( sprintf( $px, $settings['active_border_width'] ) ) . '</span></p>';

        // Only a height: the map keeps its shape, so the width follows from it and from the column.
        echo '<p><label for="wpsl-region-map-height">' . esc_html__( 'Maximum height of the map', 'easyregions-store-locator-maps' ) . '</label>';
        echo '<input type="range" class="wpsl-region-slider" id="wpsl-region-map-height" name="wpsl_region_maps[map_height]" min="' . (int) Settings::MAP_HEIGHTS[0] . '" max="' . (int) Settings::MAP_HEIGHTS[1] . '" step="50" value="' . (int) $settings['map_height'] . '" data-unit="' . esc_attr( $px ) . '">';
        echo '<span class="wpsl-region-slider-value">' . esc_html( sprintf( $px, $settings['map_height'] ) ) . '</span></p>';

        echo '<p><label for="wpsl-region-shading">' . esc_html__( 'Shading', 'easyregions-store-locator-maps' ) . '</label>';
        echo '<select id="wpsl-region-shading" name="wpsl_region_maps[shading]">';
        echo '<option value="steps"' . selected( $settings['shading'], 'steps', false ) . '>' . esc_html__( '5 steps, from light to dark', 'easyregions-store-locator-maps' ) . '</option>';
        echo '<option value="gradient"' . selected( $settings['shading'], 'gradient', false ) . '>' . esc_html__( 'A gradient: a shade for every count', 'easyregions-store-locator-maps' ) . '</option>';
        echo '</select></p>';

        echo $this->save_button(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in save_button().
        echo '</div></section>';

        // Content: what the map and its lists show.
        echo '<section id="wpsl-region-content" class="postbox"><h3><span>' . esc_html( $sections['content']['title'] ) . '</span></h3>';
        echo '<div class="inside wpsl-force-flex-container">';

        echo '<p><label for="wpsl-region-empty">' . esc_html__( 'Regions without stores', 'easyregions-store-locator-maps' ) . '</label>';
        echo '<select id="wpsl-region-empty" name="wpsl_region_maps[empty]">';
        echo '<option value="show"' . selected( $settings['empty'], 'show', false ) . '>' . esc_html__( 'Show them, muted and not clickable', 'easyregions-store-locator-maps' ) . '</option>';
        echo '<option value="hide"' . selected( $settings['empty'], 'hide', false ) . '>' . esc_html__( 'Hide them', 'easyregions-store-locator-maps' ) . '</option>';
        echo '</select></p>';

        echo '<p><label for="wpsl-region-flags">' . esc_html__( 'Country flags', 'easyregions-store-locator-maps' ) . '</label>';
        echo '<select id="wpsl-region-flags" name="wpsl_region_maps[flags]">';
        echo '<option value="show"' . selected( $settings['flags'], 'show', false ) . '>' . esc_html__( 'Show them in the lists and headings', 'easyregions-store-locator-maps' ) . '</option>';
        echo '<option value="hide"' . selected( $settings['flags'], 'hide', false ) . '>' . esc_html__( 'Hide them', 'easyregions-store-locator-maps' ) . '</option>';
        echo '</select></p>';

        echo '<p><label for="wpsl-region-labels">' . esc_html__( 'Store counts on the map', 'easyregions-store-locator-maps' );
        echo self::info( __( 'The world map never shows them: only its largest countries have room for a number. Small states on a country\'s map get a smaller one.', 'easyregions-store-locator-maps' ) ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in info().
        echo '<select id="wpsl-region-labels" name="wpsl_region_maps[labels]">';
        echo '<option value="show"' . selected( $settings['labels'], 'show', false ) . '>' . esc_html__( 'Show them, where they fit', 'easyregions-store-locator-maps' ) . '</option>';
        echo '<option value="hide"' . selected( $settings['labels'], 'hide', false ) . '>' . esc_html__( 'Hide them', 'easyregions-store-locator-maps' ) . '</option>';
        echo '</select></p>';

        echo $this->save_button(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in save_button().
        echo '</div></section>';

        $this->render_region_pages( $settings, $sections['pages']['title'] );

        echo '</form>';

        $this->render_sample_data();

        echo '</div></div>';
    }

    /**
     * The Region pages section, like WP Store Locator's Local Pages: a
     * checkbox, and below it, while ticked, the page the paths start at.
     *
     * @since  1.0.0
     * @param  array  $settings The saved settings.
     * @param  string $title    The section's title.
     * @return void
     */
    private function render_region_pages( $settings, $title ) {
        $plain = '' === (string) get_option( 'permalink_structure' );
        $pages = self::map_pages( (int) $settings['region_page'] );
        $on    = ! empty( $settings['region_pages'] ) && ! $plain;
        $page  = (int) $settings['region_page'];

        // The saved page while it can't be used ( a draft, in the Trash, without its map, the front page ):
        // it stays the choice, so saving another setting doesn't move region pages to another page or to none.
        $kept = $page > 0 && ! isset( $pages[ $page ] ) && 'page' === get_post_type( $page ) ? $page : 0;

        // One page with a map is the obvious choice.
        if ( ! $kept && ! isset( $pages[ $page ] ) && 1 === count( $pages ) ) {
            $page = (int) key( $pages );
        }

        $kept_title = $kept ? get_the_title( $kept ) : '';
        $kept_title = '' !== $kept_title ? $kept_title : __( '(no title)', 'easyregions-store-locator-maps' );
        /* translators: %s: page title */
        $kept_note  = $kept ? '<p class="wpsl-region-pages-note">' . esc_html( sprintf( __( 'The map page, %s, can\'t be used now: it is not published, has no map, or is the site\'s front page. Region pages work again once it is back, or use another page with the map.', 'easyregions-store-locator-maps' ), $kept_title ) ) . '</p>' : '';

        echo '<section id="wpsl-region-pages" class="postbox"><h3><span>' . esc_html( $title ) . '</span></h3>';
        echo '<div class="inside wpsl-force-flex-container">';

        echo '<p><label for="wpsl-region-pages-active">' . esc_html__( 'Create region pages?', 'easyregions-store-locator-maps' );
        echo self::info( __( 'Every country and state on the map gets its own address, such as /stores/australia/new-south-wales/, with its own page title, and goes into the sitemap, so search engines can list it.', 'easyregions-store-locator-maps' ) ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in info().
        // A disabled toggle is not sent: with plain permalinks the saved choice goes along hidden, so saving other settings keeps it.
        if ( $plain && ! empty( $settings['region_pages'] ) ) {
            echo '<input type="hidden" name="wpsl_region_maps[region_pages]" value="1">';
        }

        echo '<input type="checkbox" value="1" name="wpsl_region_maps[region_pages]" id="wpsl-region-pages-active" class="wpsl-region-pages-toggle wpsl-toggle-pending"' . checked( $on, true, false ) . disabled( $plain, true, false ) . '></p>';

        if ( $plain ) {
            // The why, and on a line of its own, what to do about it.
            echo '<p class="wpsl-region-pages-note">' . esc_html__( 'Region pages need pretty permalinks.', 'easyregions-store-locator-maps' ) . '<br>';
            /* translators: %s: link to Settings > Permalinks */
            echo wp_kses( sprintf( __( 'Choose a structure other than Plain under %s.', 'easyregions-store-locator-maps' ), '<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Settings › Permalinks', 'easyregions-store-locator-maps' ) . '</a>' ), [ 'a' => [ 'href' => [] ] ] ) . '</p>';
        }

        echo '<div class="wpsl-region-pages-options"' . ( $on ? '' : ' hidden' ) . '>';

        if ( $pages ) {
            $info = self::info( __( 'The page with the map the addresses start at. Its own slug is the start: change the page\'s slug to change it. Maps on other pages keep their ?wpsl_region= links.', 'easyregions-store-locator-maps' ) );

            if ( 1 === count( $pages ) && ! $kept ) {
                // One page with the map: nothing to choose, so it is named, not offered in a list of one.
                echo '<p class="wpsl-region-page-row"><label>' . esc_html__( 'Map page', 'easyregions-store-locator-maps' ) . $info . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in info().
                $single = current( $pages );
                $edit   = get_edit_post_link( key( $pages ), 'raw' );
                $title  = isset( $single['title'] ) ? $single['title'] : $single['label'];
                $title  = $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );

                echo '<span class="wpsl-region-page-single">' . $title . ( isset( $single['path'] ) ? ' (' . esc_html( $single['path'] ) . ')' : '' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
                echo '<input type="hidden" name="wpsl_region_maps[region_page]" value="' . (int) key( $pages ) . '"></p>';
            } else {
                echo '<p><label for="wpsl-region-page">' . esc_html__( 'Map page', 'easyregions-store-locator-maps' ) . $info . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in info().
                echo '<select id="wpsl-region-page" name="wpsl_region_maps[region_page]">';

                if ( $kept ) {
                    /* translators: %s: page title */
                    echo '<option value="' . (int) $kept . '" data-example="" selected="selected">' . esc_html( sprintf( __( '%s (can\'t be used now)', 'easyregions-store-locator-maps' ), $kept_title ) ) . '</option>';
                }

                foreach ( $pages as $id => $item ) {
                    echo '<option value="' . (int) $id . '" data-example="' . esc_attr( $item['example'] ) . '"' . selected( $page, $id, false ) . '>' . esc_html( $item['label'] ) . '</option>';
                }

                echo '</select></p>';
            }

            $example = $kept ? '' : ( isset( $pages[ $page ] ) ? $pages[ $page ]['example'] : current( $pages )['example'] );

            echo '<p class="wpsl-region-pages-example"' . ( '' === $example ? ' hidden' : '' ) . '>' . esc_html__( 'Example:', 'easyregions-store-locator-maps' ) . ' <code id="wpsl-region-page-example">' . esc_html( $example ) . '</code></p>';
            echo $kept_note; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built.
        } elseif ( $kept ) {
            echo '<input type="hidden" name="wpsl_region_maps[region_page]" value="' . (int) $kept . '">';
            echo $kept_note; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built.
        } else {
            echo '<p class="wpsl-region-pages-note">' . esc_html__( 'No page has the map yet. Add the Region Map block or the shortcode to a page, or create one on the Status tab, then pick it here.', 'easyregions-store-locator-maps' ) . '</p>';
        }

        echo '</div>';

        echo $this->save_button(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in save_button().
        echo '</div></section>';
    }

    /**
     * The published pages with a map, for the Map page choice.
     *
     * @since  1.0.0
     * @param  int $include A page to list even when it is not among the first 500.
     * @return array ID => [ 'label' => title and path, 'title', 'path', 'example' => an example address ].
     */
    public static function map_pages( $include = 0 ) {
        global $wpdb;

        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY post_title LIMIT 500", '%' . $wpdb->esc_like( '<!-- wp:wpsl/region-map' ) . '%', '%' . $wpdb->esc_like( '[wpsl_region_map' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No core API searches post content for a block.
        $pages = [];

        // The page picked before is always in the list, also on a site with more than 500 map pages.
        if ( $include && ! in_array( (string) $include, $ids, true ) && 'publish' === get_post_status( $include ) && 'page' === get_post_type( $include ) ) {
            array_unshift( $ids, (string) $include );
        }

        // All the pages in one query, not one for each.
        _prime_post_caches( array_map( 'intval', $ids ), false, false );

        foreach ( array_map( 'intval', $ids ) as $id ) {
            $post = get_post( $id );
            $raw  = $post ? Region_Urls::map_atts( $post->post_content ) : null;

            // The front page can't be the region page: its paths would start at the site's root.
            if ( null === $raw || Region_Urls::is_front_page( $id ) ) {
                continue;
            }

            $path  = (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH );
            $atts  = Attributes::sanitize( $raw, [] );
            $fixed = ! in_array( $atts['region'], [ 'auto', 'world' ], true ) && ! Region_Groups::is_group( $atts['region'] );

            // A map fixed to one country starts its paths at the state.
            $example = home_url( trailingslashit( $path ) . ( $fixed ? 'california/' : 'australia/new-south-wales/' ) );

            $title = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'easyregions-store-locator-maps' );

            $pages[ $id ] = [
                /* translators: 1: page title, 2: its path */
                'label'   => sprintf( __( '%1$s (%2$s)', 'easyregions-store-locator-maps' ), $title, $path ),
                'title'   => $title,
                'path'    => $path,
                'example' => $example,
            ];
        }

        /**
         * Filters the pages offered as the region page in Settings › Region pages.
         *
         * @since 1.0.0
         * @param array $pages Page ID => [ 'label' => title and path, 'example' => an example address ].
         */
        return (array) apply_filters( 'wpsl_region_maps_map_pages', $pages );
    }

    /**
     * The Settings tab's sections, in the order of its nav.
     *
     * @since  1.0.0
     * @return array Key => [ 'title' => ..., 'icon' => a WP Store Locator icon class ].
     */
    private function sections() {
        return [
            'appearance'  => [ 'title' => __( 'Appearance', 'easyregions-store-locator-maps' ), 'icon' => 'wpsl-icon-theme' ],
            'content'     => [ 'title' => __( 'Content', 'easyregions-store-locator-maps' ), 'icon' => 'wpsl-icon-map' ],
            'pages'       => [ 'title' => __( 'Region pages', 'easyregions-store-locator-maps' ), 'icon' => 'wpsl-region-icon-pages' ],
            'sample-data' => [ 'title' => __( 'Sample data', 'easyregions-store-locator-maps' ), 'icon' => 'wpsl-icon-download' ],
        ];
    }

    /**
     * A section's Save button.
     *
     * @since  1.0.0
     * @return string
     */
    private function save_button() {
        return '<p class="submit"><input type="submit" class="button-primary" value="' . esc_attr__( 'Save Changes', 'easyregions-store-locator-maps' ) . '"></p>';
    }

    /**
     * WP Store Locator's info icon, with its text shown on hover and focus
     * by its own script.
     *
     * @since  1.0.0
     * @param  string $text Plain text.
     * @return string
     */
    private static function info( $text ) {
        return '<span class="wpsl-info"><span class="wpsl-info-text wpsl-hide">' . esc_html( $text ) . '</span></span>';
    }

    /**
     * The Sample data section: add 500 sample places, or take them
     * away again. Its own forms, outside the settings form.
     *
     * @since  1.0.0
     * @return void
     */
    private function render_sample_data() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a notice.
        $done = isset( $_GET['sample'] ) ? sanitize_key( wp_unslash( $_GET['sample'] ) ) : '';

        echo '<section id="wpsl-region-sample-data" class="postbox"><h3><span>' . esc_html( $this->sections()['sample-data']['title'] ) . '</span></h3><div class="inside">';
        echo $this->sample_data_inside( $done ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sample_data_inside().
        echo '</div></section>';
    }

    /**
     * What the Sample data section holds: a notice about the last add or
     * remove, the text, and the Add or Remove button. The add and remove
     * script swaps it in when it is done, so the page doesn't load again.
     *
     * @since  1.0.0
     * @param  string $done 'added', 'present', 'removed' or '' for no notice.
     * @return string HTML.
     */
    public function sample_data_inside( $done = '' ) {
        $sample   = new Sample_Data( $this->plugin );
        $count    = count( $sample->ids() );
        $total    = count( $sample->stores() );
        $messages = [
            'added'   => __( 'The sample stores were added.', 'easyregions-store-locator-maps' ),
            'present' => __( 'The sample stores are already there.', 'easyregions-store-locator-maps' ),
            'removed' => __( 'The sample stores were removed.', 'easyregions-store-locator-maps' ),
        ];

        ob_start();

        if ( isset( $messages[ $done ] ) ) {
            echo '<div class="notice notice-success inline is-dismissible" role="status"><p>' . esc_html( $messages[ $done ] ) . '</p></div>';
        }

        /* translators: %s: number of sample stores */
        echo '<p class="wpsl-region-sample-intro">' . esc_html( sprintf( __( 'See the region map at work before your own stores are in: add %s museums, libraries, theatres and universities on every continent, with their categories, phone numbers and opening hours.', 'easyregions-store-locator-maps' ), number_format_i18n( $total ) ) ) . '</p>';

        if ( $count ) {
            /* translators: %s: number of sample stores on the site */
            echo '<p class="wpsl-region-sample-count">' . esc_html( sprintf( _n( '%s sample store is on your site.', '%s sample stores are on your site.', $count, 'easyregions-store-locator-maps' ), number_format_i18n( $count ) ) ) . '</p>';
            $this->sample_form( 'remove', $count, 'settings', 'button', __( 'Remove the sample stores', 'easyregions-store-locator-maps' ) );
        } elseif ( $total ) {
            /* translators: %s: number of sample stores */
            $this->sample_form( 'add', $total, 'settings', 'button-primary', sprintf( __( 'Add %s sample stores', 'easyregions-store-locator-maps' ), number_format_i18n( $total ) ) );
        }

        return (string) ob_get_clean();
    }

    /**
     * The form of a sample data button, with the progress bar admin-page.js
     * fills while it adds or removes the stores a batch at a time. Without
     * JavaScript the form posts, and the whole job runs in one request.
     *
     * @since  1.0.0
     * @param  string $task   'add' or 'remove'.
     * @param  int    $total  The stores to add, or on the site to remove.
     * @param  string $back   The tab to go back to: 'settings' or 'status'.
     * @param  string $class  The button's class.
     * @param  string $label  The button's text.
     * @return void
     */
    private function sample_form( $task, $total, $back, $class, $label ) {
        $action = 'wpsl_region_sample_' . $task;
        $doing  = 'add' === $task ? __( 'Adding sample stores', 'easyregions-store-locator-maps' ) : __( 'Removing sample stores', 'easyregions-store-locator-maps' );

        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpsl-region-sample-form" data-task="' . esc_attr( $task ) . '" data-total="' . esc_attr( (string) $total ) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
        echo '<input type="hidden" name="back" value="' . esc_attr( $back ) . '">';
        wp_nonce_field( $action );
        echo '<p class="submit"><input type="submit" class="' . esc_attr( $class ) . '" value="' . esc_attr( $label ) . '"></p>';
        // As Import & Sync shows its import: the text above the bar, never on it.
        echo '<div class="wpsl-region-progress" hidden>';
        echo '<div class="wpsl-region-progress-header"><span class="wpsl-region-progress-doing">' . esc_html( $doing ) . '</span>';
        echo '<span class="wpsl-region-progress-count" aria-hidden="true">0 / ' . esc_html( number_format_i18n( $total ) ) . '</span></div>';
        echo '<div class="wpsl-progress-bar" role="progressbar" aria-label="' . esc_attr( $doing ) . '" aria-valuemin="0" aria-valuemax="' . esc_attr( (string) $total ) . '" aria-valuenow="0">';
        echo '<div class="wpsl-progress-fill"></div>';
        echo '</div>';
        echo '<p class="wpsl-region-progress-error" role="alert" hidden data-message="' . esc_attr__( 'Something went wrong. Please try again.', 'easyregions-store-locator-maps' ) . '"></p>';
        echo '</div>';
        echo '</form>';
    }

    /**
     * Save the Settings tab.
     *
     * @since  1.0.0
     * @return void
     */
    public function save() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            wp_die( esc_html__( 'You are not allowed to change these settings.', 'easyregions-store-locator-maps' ), 403 );
        }

        check_admin_referer( 'wpsl_region_maps_save' );

        $input = isset( $_POST['wpsl_region_maps'] ) ? wp_unslash( $_POST['wpsl_region_maps'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::sanitize().

        $this->plugin->settings()->save( $input );

        $section = isset( $_POST['wpsl_region_section'] ) ? sanitize_key( wp_unslash( $_POST['wpsl_region_section'] ) ) : '';
        $hash    = isset( $this->sections()[ $section ] ) ? '#wpsl-region-' . $section : '';

        wp_safe_redirect( self::url( 'settings', [ 'updated' => 1 ] ) . $hash );
        exit;
    }
}
