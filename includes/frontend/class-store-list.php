<?php
/**
 * The stores of one region, for the panel below the map: which stores,
 * in which order, and one entry per store.
 *
 * This and Counts are the only front-end code that knows about
 * WP Store Locator's stores.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Counts;
use WPSL\Region_Maps\Core\Languages;
use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Store_List {

    /**
     * The store fields the store locator shows, from meta(): meta key => field.
     *
     * @since 1.0.0
     * @var   array|null
     */
    private $public_fields = null;

    /**
     * Stores shown per "Show more" step.
     *
     * @since 1.0.0
     * @var   int
     */
    const PER_PAGE = 20;

    /**
     * The object cache group of the store lists.
     *
     * @since 1.0.0
     * @var   string
     */
    const CACHE_GROUP = 'wpsl_region_maps';

    /**
     * WP Store Locator's translations service, or null to look it up.
     *
     * @since 1.0.0
     * @var   object|null
     */
    private $i18n;

    /**
     * WP Store Locator's settings service, or null to look it up.
     *
     * @since 1.0.0
     * @var   object|null
     */
    private $settings;

    /**
     * Store lists worked out in this request, by key, see remember().
     *
     * @since 1.0.0
     * @var   array
     */
    private $memo = [];

    /**
     * The stores' language copies.
     *
     * @since 1.0.0
     * @var   Languages
     */
    private $languages;

    /**
     * The keys of $memo also kept in the persistent object cache.
     *
     * @since 1.0.0
     * @var   bool[]
     */
    private $kept = [];

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param object|null $i18n     WP Store Locator's translations service (is_wpml_compatible(),
     *                              maybe_get_wpml_id()), or null for wpsl_get_service( 'i18n' ).
     * @param object|null $settings WP Store Locator's settings service (get_all()), or null
     *                              for wpsl_get_service( 'wpsl_settings' ).
     * @param Languages|null $languages The stores' language copies, or null for the site's own.
     */
    public function __construct( $i18n = null, $settings = null, $languages = null ) {
        $this->i18n      = $i18n;
        $this->settings  = $settings;
        $this->languages = $languages instanceof Languages ? $languages : new Languages();
    }

    /**
     * Published store IDs in a region, sorted by city (empty last) then title,
     * deduplicated to the current language under WPML (matching Counts).
     * Prefer total() and slice() when paginating in SQL.
     *
     * @since  1.0.0
     * @param  string   $level      'country' or 'admin1'.
     * @param  string   $region     The region ID.
     * @param  string[] $categories Store category slugs, sanitized; empty for all.
     * @return int[]
     */
    public function ids( $level, $region, $categories = [] ) {
        return $this->remember( 'ids', $level, $region, $categories, [], function ( $categories ) use ( $level, $region ) {
            return $this->query_ids( $level, $region, $categories );
        } );
    }

    /**
     * How many published stores a region has: the number ids() would return.
     *
     * @since  1.0.0
     * @param  string   $level      'country', 'admin1' or 'admin2'.
     * @param  string   $region     The region ID.
     * @param  string[] $categories Store category slugs, sanitized; empty for all.
     * @return int
     */
    public function total( $level, $region, $categories = [] ) {
        if ( $this->wpml() ) {
            return count( $this->ids( $level, $region, $categories ) );
        }

        // The map's counts have it, kept between requests for all stores, one category or a page's own
        // combination: no query then. Any other combination is counted for this region alone.
        $plugin = Plugin::instance();

        if ( $plugin && in_array( $level, [ 'country', 'admin1', 'admin2' ], true ) && ( count( (array) $categories ) <= 1 || $plugin->counts()->trusted( $categories ) ) ) {
            $counts = $plugin->counts()->get( $level, $categories );

            return isset( $counts[ $region ] ) ? (int) $counts[ $region ] : 0;
        }

        return (int) $this->remember( 'total', $level, $region, $categories, [], function ( $categories ) use ( $level, $region ) {
            global $wpdb;

            list( $from, $args ) = $this->from( $level, $region, $categories, false );

            return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT( DISTINCT p.ID )' . $from, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built in from() with placeholders.
        } );
    }

    /**
     * Part of the list ids() returns: $limit stores from $offset.
     *
     * @since  1.0.0
     * @param  string   $level      'country', 'admin1' or 'admin2'.
     * @param  string   $region     The region ID.
     * @param  string[] $categories Store category slugs, sanitized; empty for all.
     * @param  int      $offset     The first store, from 0.
     * @param  int      $limit      How many stores.
     * @return int[]
     */
    public function slice( $level, $region, $categories, $offset, $limit ) {
        $offset = max( 0, (int) $offset );
        $limit  = max( 0, (int) $limit );

        // With WPML a store's copies are folded into one after the query, so the database can't cut the list.
        if ( ! $limit || $this->wpml() ) {
            return $limit ? array_slice( $this->ids( $level, $region, $categories ), $offset, $limit ) : [];
        }

        return $this->remember( 'slice', $level, $region, $categories, [ $offset, $limit ], function ( $categories ) use ( $level, $region, $offset, $limit ) {
            return $this->query_ids( $level, $region, $categories, $offset, $limit );
        } );
    }

    /**
     * Memoize a store query per request, and in the persistent object cache
     * for trusted category sets (all stores, single category, or a map's own;
     * see Counts::get()) after stripping unknown categories.
     *
     * @since  1.0.0
     * @param  string   $kind       'ids', 'total' or 'slice'.
     * @param  string   $level      'country', 'admin1' or 'admin2'.
     * @param  string   $region     The region ID.
     * @param  string[] $categories Store category slugs, sanitized; empty for all.
     * @param  array    $extra      More of the key, such as the slice's offset and limit.
     * @param  callable $query      Gets the existing categories, returns the result.
     * @return mixed
     */
    private function remember( $kind, $level, $region, $categories, $extra, $query ) {
        $empty = 'total' === $kind ? 0 : [];

        if ( ! in_array( $level, [ 'country', 'admin1', 'admin2' ], true ) ) {
            return $empty;
        }

        $plugin     = Plugin::instance();
        $trusted    = $plugin && $plugin->counts()->trusted( $categories );
        $categories = array_values( array_unique( (array) $categories ) );

        if ( $categories ) {
            $categories = Counts::existing_categories( $categories );

            if ( ! $categories ) {
                return $empty;
            }

            sort( $categories );
        }

        $version = $plugin ? $plugin->counts()->version() : 0;
        $key     = $kind . ':' . md5( wp_json_encode( [ $level, (string) $region, $categories, $extra, $version, $this->languages->current(), $this->languages->show_originals() ] ) );

        $cached = $plugin && wp_using_ext_object_cache() && ( count( $categories ) <= 1 || $trusted );

        if ( array_key_exists( $key, $this->memo ) ) {
            // Worked out earlier in this request, before the page's map trusted its categories: kept from here on.
            if ( $cached && empty( $this->kept[ $key ] ) ) {
                wp_cache_set( $key, $this->memo[ $key ], self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
                $this->kept[ $key ] = true;
            }

            return $this->memo[ $key ];
        }

        if ( $cached ) {
            $kept = wp_cache_get( $key, self::CACHE_GROUP );

            if ( false !== $kept ) {
                $this->memo[ $key ] = $kept;

                return $kept;
            }
        }

        $result = $query( $categories );

        if ( $cached ) {
            wp_cache_set( $key, $result, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
            $this->kept[ $key ] = true;
        }

        $this->memo[ $key ] = $result;

        return $result;
    }

    /**
     * WP Store Locator's translations service while WPML is on: then a
     * store's language copies are folded into one, as Counts does.
     *
     * @since  1.0.0
     * @return object|null
     */
    private function wpml() {
        $i18n = $this->i18n;

        if ( null === $i18n && function_exists( 'wpsl_get_service' ) ) {
            $i18n = wpsl_get_service( 'i18n' );
        }

        return is_object( $i18n ) && method_exists( $i18n, 'is_wpml_compatible' ) && $i18n->is_wpml_compatible() ? $i18n : null;
    }

    /**
     * The FROM and WHERE of a region's published stores.
     *
     * @since  1.0.0
     * @param  string   $level      'country', 'admin1' or 'admin2'.
     * @param  string   $region     The region ID.
     * @param  string[] $categories Existing store category slugs; empty for all.
     * @param  bool     $city       Whether to join the city, to sort by.
     * @return array    [ SQL with placeholders, its arguments ].
     */
    private function from( $level, $region, $categories, $city ) {
        global $wpdb;

        $sql  = " FROM {$wpdb->posts} p"
            . " INNER JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = %s AND r.meta_value = %s"
            . ( $city ? " LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = 'wpsl_city'" : '' );
        $args = [ 'wpsl_region_' . $level, $region ];

        if ( $categories ) {
            $sql .= " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID"
                . " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'wpsl_store_category'"
                . " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug IN (" . implode( ',', array_fill( 0, count( $categories ), '%s' ) ) . ')';
            $args = array_merge( $args, $categories );
        }

        $sql .= " WHERE p.post_type = 'wpsl_stores' AND p.post_status = 'publish' AND p.post_password = ''";

        return [ $sql, $args ];
    }

    /**
     * The stores of a region, from the database, sorted. See ids().
     *
     * @since  1.0.0
     * @param  string   $level      'country', 'admin1' or 'admin2'.
     * @param  string   $region     The region ID.
     * @param  string[] $categories Existing store category slugs; empty for all.
     * @param  int      $offset     The first store, with $limit.
     * @param  int      $limit      How many stores; 0 for all. Not with WPML, see slice().
     * @return int[]
     */
    private function query_ids( $level, $region, $categories, $offset = 0, $limit = 0 ) {
        global $wpdb;

        list( $from, $args ) = $this->from( $level, $region, $categories, true );

        $sql = 'SELECT p.ID' . $from . " GROUP BY p.ID ORDER BY COALESCE( MIN( c.meta_value ), '' ) = '', MIN( c.meta_value ), MIN( p.post_title ), p.ID";

        if ( $limit ) {
            $sql   .= ' LIMIT %d OFFSET %d';
            $args[] = (int) $limit;
            $args[] = (int) $offset;
        }

        $ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built in from() with placeholders.
        $i18n = $this->wpml();

        if ( ! $i18n ) {
            return $ids;
        }

        // A store and its translation come back once, as the copy in the
        // current language, and only when that copy is published.
        return array_values( array_unique( Counts::current_language_ids( $i18n, $ids, $this->languages ) ) );
    }

    /**
     * The address lines of a store, in WP Store Locator's address format.
     *
     * @since  1.0.0
     * @param  int $id The store ID.
     * @return string[] Unescaped lines.
     */
    public function address_lines( $id ) {
        $lines = [];

        foreach ( [ 'wpsl_address', 'wpsl_address2' ] as $key ) {
            $value = $this->meta( $id, $key );

            if ( '' !== $value ) {
                $lines[] = $value;
            }
        }

        $parts = explode( '_', $this->setting( 'ux', 'address_format', 'city_state_zip' ) );
        $line  = '';

        foreach ( $parts as $i => $part ) {
            if ( 'comma' === $part ) {
                continue;
            }

            $value = $this->meta( $id, 'wpsl_' . $part );

            if ( '' === $value ) {
                continue;
            }

            $line .= $value . ( isset( $parts[ $i + 1 ] ) && 'comma' === $parts[ $i + 1 ] ? ', ' : ' ' );
        }

        $line = trim( $line, ', ' );

        if ( '' !== $line ) {
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Retrieves a trimmed store meta value if permitted by public frontend field filters.
     *
     * @since  1.0.0
     * @param  int    $id  The store ID.
     * @param  string $key The meta key, "wpsl_phone".
     * @return string
     */
    public function meta( $id, $key ) {
        if ( null === $this->public_fields ) {
            $fields = [];

            foreach ( [ 'address', 'address2', 'city', 'state', 'zip', 'country' ] as $name ) {
                $fields[ 'wpsl_' . $name ] = [ 'name' => $name ];
            }

            $fields['wpsl_lat']   = [ 'name' => 'lat', 'type' => 'numeric' ];
            $fields['wpsl_lng']   = [ 'name' => 'lng', 'type' => 'numeric' ];
            $fields['wpsl_phone'] = [ 'name' => 'phone', 'type' => 'phone' ];
            $fields['wpsl_email'] = [ 'name' => 'email', 'type' => 'email' ];
            $fields['wpsl_url']   = [ 'name' => 'url', 'type' => 'url' ];

            // WP Store Locator's own filter, on the fields this list uses.
            $this->public_fields = (array) apply_filters( 'wpsl_frontend_meta_fields', $fields ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Store Locator's hook.
        }

        return isset( $this->public_fields[ $key ] ) ? trim( (string) get_post_meta( $id, $key, true ) ) : '';
    }

    /**
     * Where "View store" goes: the store page when WP Store Locator's store
     * pages are on, otherwise the store's own URL, otherwise nowhere.
     *
     * @since  1.0.0
     * @param  int $id The store ID.
     * @return string The URL, or ''.
     */
    public function store_url( $id ) {
        if ( $this->setting( 'local_pages', 'permalinks', false ) ) {
            return (string) get_permalink( $id );
        }

        return $this->meta( $id, 'wpsl_url' );
    }

    /**
     * Retrieves icon settings and styling for detailed store cards.
     *
     * @since  1.0.0
     * @param  string $setting The icons attribute: 'auto' follows "Use icons?", 'true' or 'false' overrule it.
     * @return array {
     *     @type bool     $enabled Whether the icons show.
     *     @type string[] $classes Row ( address, phone, email ) => icon font class.
     *     @type string   $color   A hex color, or '' for the theme's text color.
     * }
     */
    public function icon_settings( $setting = 'auto' ) {
        $icons = $this->setting( 'appearance', 'icons', [] );
        $icons = is_array( $icons ) ? $icons : [];
        $pick  = function ( $key, $default ) use ( $icons ) {
            $value = isset( $icons[ $key ] ) && is_string( $icons[ $key ] ) ? sanitize_html_class( $icons[ $key ] ) : '';

            return '' === $value ? $default : $value;
        };

        $color  = '';
        $colors = $this->setting( 'appearance', 'theme_colors', [] );

        if ( $this->setting( 'appearance', 'overwrite_theme_styles', false ) && is_array( $colors ) && isset( $colors['listing_icons_color'] ) && is_string( $colors['listing_icons_color'] ) ) {
            $color = (string) sanitize_hex_color( $colors['listing_icons_color'] );
        }

        return [
            'enabled' => 'auto' === $setting ? ! empty( $icons['enabled'] ) : 'true' === $setting,
            'classes' => [
                'address' => 'wpsl-icon-address-' . $pick( 'address', 'marker' ),
                'phone'   => 'wpsl-icon-' . $pick( 'phone', 'phone' ),
                'email'   => 'wpsl-icon-' . $pick( 'email', 'email' ),
            ],
            'color'   => $color,
        ];
    }

    /**
     * Generates a directions URL using the configured map service (Google Maps or OpenStreetMap).
     *
     * @since  1.0.0
     * @param  int $id The store ID.
     * @return string The URL, or '' without an address or coordinates.
     */
    public function directions_url( $id ) {
        $lat = $this->meta( $id, 'wpsl_lat' );
        $lng = $this->meta( $id, 'wpsl_lng' );
        $has = is_numeric( $lat ) && is_numeric( $lng );

        if ( 'gmaps' === $this->setting( 'api', 'active_map_service', 'gmaps' ) ) {
            $parts = [];

            foreach ( [ 'wpsl_address', 'wpsl_city', 'wpsl_zip', 'wpsl_country' ] as $key ) {
                $value = $this->meta( $id, $key );

                if ( '' !== $value ) {
                    $parts[] = $value;
                }
            }

            $destination = implode( ', ', $parts );

            if ( ( '' === $destination || apply_filters( 'wpsl_force_direction_coordinates', false ) ) && $has ) {
                $destination = $lat . ',' . $lng;
            }

            if ( '' === $destination ) {
                return '';
            }

            $mode = function_exists( 'wpsl_get_directions_travel_mode' ) ? (string) wpsl_get_directions_travel_mode() : 'driving';

            return 'https://maps.google.com/maps?saddr=&daddr=' . rawurlencode( $destination ) . '&travelmode=' . rawurlencode( $mode );
        }

        return $has ? 'https://www.openstreetmap.org/directions?from=&to=' . rawurlencode( $lat . ',' . $lng ) : '';
    }

    /**
     * One store's entry in the panel.
     *
     * @since  1.0.0
     * @param  int   $id   The store ID.
     * @param  array $atts The map's cleaned attributes.
     * @return string HTML.
     */
    public function entry( $id, $atts ) {
        $name = get_the_title( $id );
        $name = '' !== $name ? $name : '#' . $id;
        $url  = $this->store_url( $id );
        $html = isset( $atts['template'] ) && 'simple' === $atts['template'] ? $this->simple_entry( $id, $name, $url ) : $this->card( $id, $atts, $name, $url );

        /**
         * Filters one store's entry in the panel. WP Store Locator Pro
         * renders its card-builder cards here.
         *
         * @since 1.0.0
         * @param string $html The entry, an <li>.
         * @param int    $id   The store ID.
         * @param array  $atts The map's cleaned attributes.
         */
        return (string) apply_filters( 'wpsl_region_maps_store_entry', $html, $id, $atts );
    }

    /**
     * The simple entry: the name, the address and a link to the store.
     *
     * @since  1.0.0
     * @param  int    $id   The store ID.
     * @param  string $name The store's name.
     * @param  string $url  Where "View store" goes, or ''.
     * @return string HTML, an <li>.
     */
    private function simple_entry( $id, $name, $url ) {
        $lines = $this->address_lines( $id );
        $html  = '<li class="wpsl-region-map__store">';
        $html .= '<span class="wpsl-region-map__store-name">' . esc_html( $name ) . '</span>';

        if ( $lines ) {
            $html .= '<span class="wpsl-region-map__store-address">' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</span>';
        }

        if ( '' !== $url ) {
            /* translators: %s: the store's name */
            $label = sprintf( __( 'View store: %s', 'easyregions-store-locator-maps' ), $name );
            $html .= '<a class="wpsl-region-map__store-link" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'View store', 'easyregions-store-locator-maps' ) . '</a>';
        }

        return $html . '</li>';
    }

    /**
     * Renders a detailed store card list item with address, contact info, and action links.
     *
     * @since  1.0.0
     * @param  int    $id   The store ID.
     * @param  array  $atts The map's cleaned attributes.
     * @param  string $name The store's name.
     * @param  string $url  Where the name links to, or ''.
     * @return string HTML, an <li>.
     */
    private function card( $id, $atts, $name, $url ) {
        $icons   = $this->icon_settings( isset( $atts['icons'] ) ? $atts['icons'] : 'auto' );
        $lines   = $this->address_lines( $id );
        $phone   = $this->meta( $id, 'wpsl_phone' );
        $email   = sanitize_email( $this->meta( $id, 'wpsl_email' ) );
        $website = $this->meta( $id, 'wpsl_url' );

        $row = function ( $key, $label ) use ( $icons ) {
            if ( $icons['enabled'] ) {
                return '<span class="wpsl-region-map__icon ' . esc_attr( $icons['classes'][ $key ] ) . '" aria-hidden="true"></span>';
            }

            return '' === $label ? '' : '<strong>' . esc_html( $label ) . '</strong> ';
        };

        $html  = '<li class="wpsl-region-map__store wpsl-region-map__card' . ( $icons['enabled'] ? ' wpsl-region-map__card--icons' : '' ) . '"' . ( '' !== $icons['color'] ? ' style="--wpsl-region-icon-color:' . esc_attr( $icons['color'] ) . '"' : '' ) . '>';
        $html .= '<h3 class="wpsl-region-map__card-name">' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '</h3>';
        $html .= '<div class="wpsl-region-map__card-body">';

        if ( $lines ) {
            $html .= '<p class="wpsl-region-map__card-row wpsl-region-map__card-address">' . $row( 'address', '' ) . '<span>' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</span></p>';
        }

        if ( '' !== $phone ) {
            $html .= '<p class="wpsl-region-map__card-row wpsl-region-map__card-phone">' . $row( 'phone', __( 'Phone:', 'easyregions-store-locator-maps' ) ) . '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a></p>';
        }

        if ( is_email( $email ) ) {
            $html .= '<p class="wpsl-region-map__card-row wpsl-region-map__card-email">' . $row( 'email', __( 'Email:', 'easyregions-store-locator-maps' ) ) . '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a></p>';
        }

        $html .= '</div>';

        $buttons    = '';
        $directions = $this->directions_url( $id );

        if ( '' !== $directions ) {
            /* translators: %s: the store's name */
            $buttons .= '<a class="wpsl-region-map__button" href="' . esc_url( $directions ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr( sprintf( __( 'Directions to %s', 'easyregions-store-locator-maps' ), $name ) ) . '">' . esc_html__( 'Directions', 'easyregions-store-locator-maps' ) . '</a>';
        }

        if ( self::is_web_url( $website ) ) {
            /* translators: %s: the store's name */
            $buttons .= '<a class="wpsl-region-map__button wpsl-region-map__button--outline" href="' . esc_url( $website ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr( sprintf( __( 'Website of %s', 'easyregions-store-locator-maps' ), $name ) ) . '">' . esc_html__( 'Website', 'easyregions-store-locator-maps' ) . '</a>';
        }

        if ( '' !== $buttons ) {
            $html .= '<p class="wpsl-region-map__card-buttons">' . $buttons . '</p>';
        }

        return $html . '</li>';
    }

    /**
     * One WP Store Locator setting.
     *
     * @since  1.0.0
     * @param  string $group   The settings group, e.g. 'ux'.
     * @param  string $key     The setting.
     * @param  mixed  $default Returned when the setting can't be read.
     * @return mixed
     */
    private function setting( $group, $key, $default ) {
        $settings = $this->settings;

        if ( null === $settings && function_exists( 'wpsl_get_service' ) ) {
            $settings = wpsl_get_service( 'wpsl_settings' );
        }

        $all = is_object( $settings ) && method_exists( $settings, 'get_all' ) ? $settings->get_all() : [];

        return isset( $all[ $group ][ $key ] ) ? $all[ $group ][ $key ] : $default;
    }

    /**
     * Whether a store's website is a link to show: an http or https URL with a host. Only its form is
     * checked: wp_http_validate_url() looks up every host in DNS, which made each card list wait on it.
     *
     * @since  1.0.0
     * @param  string $url The store's URL.
     * @return bool
     */
    public static function is_web_url( $url ) {
        $url = trim( (string) $url );

        if ( '' === $url || wp_kses_bad_protocol( $url, [ 'http', 'https' ] ) !== $url ) {
            return false;
        }

        $parts = wp_parse_url( $url );

        return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] ) && in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) && '' !== trim( $parts['host'], '.' );
    }

}
