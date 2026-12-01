<?php
/**
 * Handles rewrite rules, canonical URLs, and sitemaps for region pages.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Frontend;

use WPSL\Region_Maps\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Region_Urls {

    /**
     * The query variable the rewrite rule fills with the path after the page.
     *
     * @since 1.0.0
     * @var   string
     */
    const QUERY_VAR = 'wpsl_region_path';

    /**
     * The option that remembers what the rewrite rules were last flushed
     * for, so they are flushed again only when that changes: '' while
     * region pages are off, else [ 'key' => the page, its address and what
     * its paths depend on, 'first' => the first path segments, as a pattern ].
     *
     * @since 1.0.0
     * @var   string
     */
    const REWRITE_OPTION = 'wpsl_region_maps_rewrite';

    /**
     * Letters WordPress leaves in a slug as percent-encoded bytes, with the
     * plain letter they are written as: Gəncə, Al Muḩarraq, Kaḷutara.
     *
     * @since 1.0.0
     * @var   array
     */
    const SLUG_LETTERS = [
        'ə' => 'e',
        'Ə' => 'E',
        'ḩ' => 'h',
        'Ḩ' => 'H',
        'ḷ' => 'l',
        'Ḷ' => 'L',
        'ṭ' => 't',
        'Ṭ' => 'T',
        'ḍ' => 'd',
        'Ḍ' => 'D',
        'ṇ' => 'n',
        'Ṇ' => 'N',
    ];

    /**
     * The booted engine.
     *
     * @since 1.0.0
     * @var   Plugin
     */
    private $plugin;

    /**
     * The region page's ID for this request, once worked out; 0 when region pages are off.
     *
     * @since 1.0.0
     * @var   int|null
     */
    private $page_id = null;

    /**
     * The cleaned attributes of the first map on the region page, once read.
     *
     * @since 1.0.0
     * @var   array|null
     */
    private $atts = null;

    /**
     * The region the current request's path names, or null.
     *
     * @since 1.0.0
     * @var   string|null
     */
    private $current = null;

    /**
     * Slugs per parent region, kept for the request.
     *
     * @since 1.0.0
     * @var   array
     */
    private $slugs = [];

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
        add_filter( 'query_vars',           [ $this, 'query_vars' ] );
        add_action( 'init',                 [ $this, 'add_rule' ], 20 );
        add_action( 'template_redirect',    [ $this, 'template_redirect' ], 1 );
        add_filter( 'redirect_canonical',   [ $this, 'redirect_canonical' ] );

        add_filter( 'document_title_parts', [ $this, 'title_parts' ] );
        add_filter( 'get_canonical_url',    [ $this, 'canonical_url' ], 10, 2 );

        // Yoast SEO and Rank Math print their own title and canonical link.
        add_filter( 'wpseo_title',                  [ $this, 'title' ] );
        add_filter( 'wpseo_opengraph_title',        [ $this, 'title' ] );
        add_filter( 'wpseo_canonical',              [ $this, 'canonical' ] );
        add_filter( 'wpseo_opengraph_url',          [ $this, 'canonical' ] );
        add_filter( 'rank_math/frontend/title',     [ $this, 'title' ] );
        add_filter( 'rank_math/frontend/canonical', [ $this, 'canonical' ] );

        add_action( 'wp_sitemaps_init', [ $this, 'sitemap' ] );

        // A change to the page's address or status moves the rule with it.
        add_action( 'post_updated',   [ $this, 'forget_page' ], 10, 2 );
        add_action( 'trashed_post',   [ $this, 'forget_page' ] );
        add_action( 'untrashed_post', [ $this, 'forget_page' ] );
        add_action( 'deleted_post',   [ $this, 'forget_page' ], 10, 2 );
    }

    /**
     * The path after the region page, from the rewrite rule.
     *
     * @since  1.0.0
     * @param  string[] $vars Public query variables.
     * @return string[]
     */
    public function query_vars( $vars ) {
        $vars[] = self::QUERY_VAR;

        return $vars;
    }

    /**
     * Whether a page is the site's static front page. It can't be the
     * region page: its address is the site's root, so its paths would be
     * /australia/, in the way of every other address on the site.
     *
     * @since  1.0.0
     * @param  int $id A page ID.
     * @return bool
     */
    public static function is_front_page( $id ) {
        return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $id;
    }

    /**
     * The region page: the page picked in the settings, while region pages
     * are on, the site has pretty permalinks, and the page is published,
     * still holds a map and is not the front page.
     *
     * @since  1.0.0
     * @return int The page ID, 0 when region pages are off.
     */
    public function page_id() {
        if ( null !== $this->page_id ) {
            return $this->page_id;
        }

        $this->page_id = 0;
        $settings      = $this->plugin->settings()->get();

        if ( empty( $settings['region_pages'] ) || empty( $settings['region_page'] ) || '' === (string) get_option( 'permalink_structure' ) ) {
            return 0;
        }

        // Checked by an earlier request, for these settings: read with the site's options, not loaded.
        $saved = get_option( self::REWRITE_OPTION, '' );

        if ( is_array( $saved ) && isset( $saved['for'], $saved['page'] ) && $saved['for'] === $this->fingerprint() ) {
            $this->page_id = (int) $saved['page'];

            return $this->page_id;
        }

        $page = get_post( (int) $settings['region_page'] );

        if ( $page && 'page' === $page->post_type && 'publish' === $page->post_status && ! self::is_front_page( $page->ID ) && null !== self::map_atts( $page->post_content ) ) {
            $this->page_id = (int) $page->ID;
        }

        return $this->page_id;
    }

    /**
     * Whether region pages are on and working.
     *
     * @since  1.0.0
     * @return bool
     */
    public function active() {
        return $this->page_id() > 0;
    }

    /**
     * Work the region page out again, after a page changed.
     *
     * @since  1.0.0
     * @return void
     */
    public function forget_page( $post_id = 0, $post = null ) {
        $this->page_id = null;
        $this->atts    = null;

        // A page changed: its status, content or address, or a parent's address. Check the region page
        // again on the next request. Changes to other posts, such as stores, leave the check standing.
        $post_id = (int) $post_id;
        $type    = $post instanceof \WP_Post ? $post->post_type : ( $post_id ? get_post_type( $post_id ) : 'page' );
        $saved   = get_option( self::REWRITE_OPTION, '' );

        if ( 'page' === $type && is_array( $saved ) && isset( $saved['for'] ) && '' !== $saved['for'] ) {
            $saved['for'] = '';
            update_option( self::REWRITE_OPTION, $saved, true );
        }
    }

    /**
     * What a saved check of the region page depends on, apart from the page
     * itself: the settings, the permalinks, the front page, the map data
     * and this plugin's version.
     *
     * @since  1.0.0
     * @return string
     */
    private function fingerprint() {
        $settings = $this->plugin->settings()->get();

        return md5( wp_json_encode( [
            ! empty( $settings['region_pages'] ),
            (int) $settings['region_page'],
            (string) get_option( 'permalink_structure' ),
            (string) get_option( 'show_on_front' ),
            (int) get_option( 'page_on_front' ),
            $this->plugin->manifest()->data_version(),
            Plugin::VERSION,
            Plugin::levels(),
        ] ) );
    }

    /**
     * Registers rewrite rules for the region page and flushes if changed.
     *
     * @since  1.0.0
     * @return void
     */
    public function add_rule() {
        $saved = get_option( self::REWRITE_OPTION, null );
        $store = '';

        // Kept, empty, while region pages are off: an option that isn't there is asked for on every request.
        if ( null === $saved ) {
            add_option( self::REWRITE_OPTION, '', '', true );
            $saved = '';
        }

        $for = $this->fingerprint();

        // The check of the page and its rule stand until the settings or a page change ( see forget_page() ).
        if ( is_array( $saved ) && isset( $saved['for'], $saved['page'], $saved['uri'], $saved['first'] ) && $saved['for'] === $for ) {
            $store = $saved;
        } elseif ( $this->active() ) {
            $store = [ 'for' => $for, 'page' => $this->page_id(), 'uri' => get_page_uri( $this->page_id() ), 'first' => $this->first_segments() ];
        } elseif ( $this->plugin->settings()->get()['region_pages'] ) {
            // On, but the page can't be used: remembered too, so a request doesn't load it to find that out.
            $store = [ 'for' => $for, 'page' => 0, 'uri' => '', 'first' => '' ];
        }

        if ( is_array( $store ) && $store['page'] && '' !== $store['first'] ) {
            add_rewrite_rule( '^' . preg_quote( $store['uri'], '#' ) . '/((?i:' . $store['first'] . ')(?:/[^/]+){0,2})/?$', 'index.php?page_id=' . (int) $store['page'] . '&' . self::QUERY_VAR . '=$matches[1]', 'top' );
        }

        // The rules change only when the page, its address or its first segments do, not with every new check.
        $rule = function ( $value ) {
            return is_array( $value ) && ! empty( $value['page'] ) && isset( $value['uri'], $value['first'] ) ? [ $value['page'], $value['uri'], $value['first'] ] : null;
        };

        if ( $saved !== $store ) {
            update_option( self::REWRITE_OPTION, $store, true );

            if ( $rule( $saved ) !== $rule( $store ) ) {
                flush_rewrite_rules( false );
            }
        }
    }

    /**
     * The first segment a region path can have, as the inside of a pattern:
     * the slug and the code of every region right below the map's start.
     *
     * @since  1.0.0
     * @return string 'australia|au|austria|at|...', or '' when the map has no regions below its start.
     */
    private function first_segments() {
        $segments = [];

        foreach ( $this->slugs( $this->base() ) as $id => $slug ) {
            $segments[ $slug ]                     = true;
            $segments[ self::code( (string) $id ) ] = true;
        }

        $segments = array_map( 'strval', array_keys( $segments ) );

        // Longest first: of two segments that start the same, the whole one has to match.
        usort( $segments, function ( $a, $b ) {
            return strlen( $b ) - strlen( $a ) ?: strcmp( $a, $b );
        } );

        return implode( '|', array_map( function ( $segment ) {
            return preg_quote( $segment, '#' );
        }, array_filter( $segments, 'strlen' ) ) );
    }

    /**
     * The attributes of the first map in some content: the first Region Map
     * block, or else the first [wpsl_region_map] shortcode.
     *
     * @since  1.0.0
     * @param  string $content Post content.
     * @return array|null Raw attributes, or null when there is no map.
     */
    public static function map_atts( $content ) {
        $content = (string) $content;

        if ( false !== strpos( $content, '<!-- wp:wpsl/region-map' ) ) {
            $found = self::find_block( parse_blocks( $content ) );

            if ( null !== $found ) {
                return $found;
            }
        }

        if ( false !== strpos( $content, '[' . Shortcode::TAG ) && preg_match( '/' . get_shortcode_regex( [ Shortcode::TAG ] ) . '/', $content, $match ) ) {
            $atts = shortcode_parse_atts( $match[3] );

            return is_array( $atts ) ? $atts : [];
        }

        return null;
    }

    /**
     * The attributes of the first Region Map block among blocks, inner blocks included.
     *
     * @since  1.0.0
     * @param  array $blocks Parsed blocks.
     * @return array|null
     */
    private static function find_block( $blocks ) {
        foreach ( $blocks as $block ) {
            if ( 'wpsl/region-map' === $block['blockName'] ) {
                return is_array( $block['attrs'] ) ? $block['attrs'] : [];
            }

            if ( ! empty( $block['innerBlocks'] ) ) {
                $found = self::find_block( $block['innerBlocks'] );

                if ( null !== $found ) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * The cleaned attributes of the region page's map.
     *
     * @since  1.0.0
     * @return array
     */
    public function atts() {
        if ( null === $this->atts ) {
            $raw        = $this->active() ? self::map_atts( get_post_field( 'post_content', $this->page_id() ) ) : [];
            $this->atts = Attributes::sanitize( is_array( $raw ) ? $raw : [], $this->plugin->settings()->get() );

            // The page's own map: the counts of its categories may be kept, as when it is rendered.
            $this->plugin->counts()->trust( $this->atts['category'] );
        }

        return $this->atts;
    }

    /**
     * Where the paths start: 'world', or the country or state the region
     * page's map is fixed to.
     *
     * @since  1.0.0
     * @return string
     */
    public function base() {
        $region = $this->atts()['region'];

        if ( 'auto' === $region || 'world' === $region || Region_Groups::is_group( $region ) ) {
            return 'world';
        }

        return $region;
    }

    /**
     * A region's code as a path segment: au for AU, nsw for AU-NSW, 06037 for US-CA~06037.
     *
     * @since  1.0.0
     * @param  string $id A region ID.
     * @return string
     */
    public static function code( $id ) {
        if ( false !== strpos( $id, '~' ) ) {
            return strtolower( explode( '~', $id, 2 )[1] );
        }

        $parts = explode( '-', $id );

        return strtolower( (string) end( $parts ) );
    }

    /**
     * The regions one level below a region, with their names.
     *
     * @since  1.0.0
     * @param  string $parent 'world', a country or a state.
     * @return array Region ID => name.
     */
    public function children( $parent ) {
        $children = [];

        if ( 'world' === $parent ) {
            $children = $this->plugin->renderer()->country_names();
        } elseif ( 2 === strlen( $parent ) ) {
            $view = $this->plugin->renderer()->geometry( $parent );

            if ( $view ) {
                foreach ( array_merge( array_column( $view['regions'], 'id' ), $view['offmap'] ) as $id ) {
                    $children[ (string) $id ] = isset( $view['names'][ $id ] ) ? (string) $view['names'][ $id ] : (string) $id;
                }
            }
        }

        /**
         * Filters the regions one level below a region, for the region page
         * paths. WP Store Locator Pro adds the counties of a state.
         *
         * @since 1.0.0
         * @param array  $children Region ID => name.
         * @param string $parent   'world', a country or a state.
         */
        return (array) apply_filters( 'wpsl_region_maps_child_regions', $children, $parent );
    }

    /**
     * The slugs of the regions below a region: the name as a slug, or the
     * code when the name has none; a slug a region before it already has
     * gets its code added, so every slug stays the same however the list grows.
     *
     * @since  1.0.0
     * @param  string $parent 'world', a country or a state.
     * @return array Region ID => slug.
     */
    public function slugs( $parent ) {
        if ( isset( $this->slugs[ $parent ] ) ) {
            return $this->slugs[ $parent ];
        }

        $children = $this->children( $parent );
        $slugs    = [];

        ksort( $children, SORT_STRING );

        foreach ( $children as $id => $name ) {
            $id = (string) $id;

            // Plain letters only: WordPress keeps a letter it has no plain form for as %c9%99, which a link would encode again.
            $slug = sanitize_title( strtr( (string) $name, self::SLUG_LETTERS ) );
            $slug = trim( (string) preg_replace( [ '/%[0-9a-f]{2}/i', '/-{2,}/' ], [ '', '-' ], $slug ), '-' );
            $slug = '' === $slug || preg_match( '/^\d+$/', $slug ) ? self::code( $id ) : $slug;

            if ( in_array( $slug, $slugs, true ) ) {
                $slug .= '-' . str_replace( '~', '-', strtolower( $id ) );
            }

            $slugs[ $id ] = $slug;
        }

        $this->slugs[ $parent ] = $slugs;

        return $slugs;
    }

    /**
     * The regions from the top down to a region: AU-NSW is AU, then AU-NSW.
     *
     * @since  1.0.0
     * @param  string $id A region ID.
     * @return string[]
     */
    private static function chain( $id ) {
        $chain = [ substr( $id, 0, 2 ) ];
        $state = explode( '~', $id, 2 )[0];

        if ( $state !== $chain[0] ) {
            $chain[] = $state;
        }

        if ( $id !== $state ) {
            $chain[] = $id;
        }

        return $chain;
    }

    /**
     * A region's path below the region page.
     *
     * @since  1.0.0
     * @param  string $id 'world', a group or a region ID.
     * @return string[]|null The segments, [] for where the map starts, null when the region has no path.
     */
    public function path( $id ) {
        $base = $this->base();

        // Where the map starts is the page itself, also on a map fixed to one country.
        if ( '' === $id ) {
            return [];
        }

        if ( 'world' === $id || Region_Groups::is_group( $id ) ) {
            return 'world' === $base ? [] : null;
        }

        if ( '' === Attributes::region_id( $id ) ) {
            return null;
        }

        $chain  = self::chain( $id );
        $parent = 'world';

        if ( 'world' !== $base ) {
            $at = array_search( $base, $chain, true );

            if ( false === $at ) {
                return null;
            }

            $parent = $base;
            $chain  = array_slice( $chain, $at + 1 );
        }

        $segments = [];

        foreach ( $chain as $region ) {
            $slugs = $this->slugs( $parent );

            if ( ! isset( $slugs[ $region ] ) ) {
                return null;
            }

            $segments[] = $slugs[ $region ];
            $parent     = $region;
        }

        return $segments;
    }

    /**
     * The region a path names.
     *
     * @since  1.0.0
     * @param  string $path The path below the region page, such as australia/new-south-wales.
     * @return array|null [ region ID, whether the path is the canonical one ], or null when it names none.
     */
    public function resolve( $path ) {
        $segments = array_values( array_filter( explode( '/', strtolower( rawurldecode( trim( (string) $path, '/' ) ) ) ), 'strlen' ) );
        $parent   = $this->base();
        $id       = $parent;
        $exact    = true;

        if ( ! $segments || count( $segments ) > 3 ) {
            return null;
        }

        foreach ( $segments as $segment ) {
            $slugs = $this->slugs( $parent );
            $id    = array_search( $segment, $slugs, true );

            // The code works too: au, nsw.
            if ( false === $id ) {
                $exact = false;

                foreach ( array_keys( $slugs ) as $child ) {
                    if ( self::code( (string) $child ) === $segment ) {
                        $id = $child;
                        break;
                    }
                }
            }

            if ( false === $id ) {
                return null;
            }

            $id     = (string) $id;
            $parent = $id;
        }

        return [ $id, $exact ];
    }

    /**
     * Whether a map's links are built as paths: the first map, on the
     * region page.
     *
     * @since  1.0.0
     * @param  string $base     The page URL the links are built on, a path with a query string.
     * @param  int    $instance The map's number on the page.
     * @return bool
     */
    public function applies( $base, $instance ) {
        if ( 1 !== (int) $instance || ! $this->active() ) {
            return false;
        }

        $page = trailingslashit( (string) wp_parse_url( get_permalink( $this->page_id() ), PHP_URL_PATH ) );
        $path = trailingslashit( (string) wp_parse_url( (string) $base, PHP_URL_PATH ) );

        return 0 === strpos( $path, $page );
    }

    /**
     * The clean URL of a region on the region page.
     *
     * @since  1.0.0
     * @param  string $id   'world', a group, '' for the start, or a region ID.
     * @param  array  $args Query arguments to add.
     * @return string|null Not escaped; null when the region has no path.
     */
    public function region_url( $id, $args = [] ) {
        $segments = $this->path( $id );

        if ( null === $segments ) {
            return null;
        }

        $url = get_permalink( $this->page_id() );

        if ( $segments ) {
            $url = trailingslashit( $url ) . user_trailingslashit( implode( '/', array_map( 'rawurlencode', $segments ) ) );
        }

        return $args ? add_query_arg( $args, $url ) : $url;
    }

    /**
     * A map link as a path, for Renderer::url().
     *
     * @since  1.0.0
     * @param  string $base     The page URL the links are built on.
     * @param  int    $instance The map's number on the page.
     * @param  string $region   The region, or '' for the map's start.
     * @param  int    $page     How far the store list is shown, from 1.
     * @return string|null Not escaped; null when the link stays a query argument.
     */
    public function build( $base, $instance, $region, $page ) {
        if ( ! $this->applies( $base, $instance ) ) {
            return null;
        }

        // Every other query argument stays: a second map's region, a language.
        parse_str( (string) wp_parse_url( (string) $base, PHP_URL_QUERY ), $args );
        unset( $args[ Renderer::param( 1 ) ], $args[ Renderer::page_param( 1 ) ] );

        if ( $page > 1 ) {
            $args[ Renderer::page_param( 1 ) ] = (int) $page;
        }

        $url = $this->region_url( $region, array_map( 'rawurlencode_deep', $args ) );

        if ( null === $url ) {
            return null;
        }

        // A path, like the links built from the request.
        $parts = wp_parse_url( $url );

        return ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
    }

    /**
     * The region the current request's path names, for the first map on
     * the region page.
     *
     * @since  1.0.0
     * @return string|null
     */
    public function current() {
        return $this->current;
    }

    /**
     * Whether a region is one the region page's map shows as itself, not
     * as the nearest level above it or its start.
     *
     * @since  1.0.0
     * @param  string $id A region ID.
     * @return bool
     */
    public function shows( $id ) {
        return $this->plugin->renderer()->resolve( $this->atts(), $id )['current'] === $id;
    }

    /**
     * On the region page: a path that names no region is not found, a
     * code path and an old ?wpsl_region= link move to the name path.
     *
     * @since  1.0.0
     * @return void
     */
    public function template_redirect() {
        if ( ! $this->active() || ! is_page( $this->page_id() ) ) {
            return;
        }

        $path = (string) get_query_var( self::QUERY_VAR );

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public, read-only map state from the URL.
        $args = wp_unslash( $_GET );
        // phpcs:enable

        $param = Renderer::param( 1 );

        if ( '' !== $path ) {
            $found = $this->resolve( $path );

            if ( null === $found || ! $this->shows( $found[0] ) ) {
                $this->not_found();
                return;
            }

            // The path says which region this is: an argument left in the URL doesn't, and goes.
            $stale = isset( $args[ $param ] );
            unset( $args[ $param ] );

            // Where the map starts is the page itself, not a second address for it.
            if ( $this->plugin->renderer()->resolve( $this->atts(), '' )['current'] === $found[0] ) {
                $this->redirect( '', $args );
                return;
            }

            if ( ! $found[1] || $stale ) {
                $this->redirect( $found[0], $args );
            }

            // Also when a redirect was held back: the map then still shows the path's region.
            $this->current = $found[0];
            return;
        }

        if ( isset( $args[ $param ] ) && is_string( $args[ $param ] ) ) {
            $id = Attributes::region_id( sanitize_text_field( $args[ $param ] ) );

            if ( '' !== $id && null !== $this->path( $id ) && $this->shows( $id ) ) {
                unset( $args[ $param ] );
                $this->redirect( $id, $args );
            }
        }
    }

    /**
     * Send the request to a region's clean URL, with the other query arguments.
     *
     * @since  1.0.0
     * @param  string $id   A region ID.
     * @param  array  $args The request's query arguments, unslashed.
     * @return void
     */
    private function redirect( $id, $args ) {
        $url = $this->region_url( $id, array_map( 'rawurlencode_deep', (array) $args ) );

        if ( null !== $url && wp_safe_redirect( $url, 301, 'EasyRegions' ) ) {
            exit;
        }
    }

    /**
     * Show the theme's not found page.
     *
     * @since  1.0.0
     * @return void
     */
    private function not_found() {
        global $wp_query;

        $wp_query->set_404();
        status_header( 404 );
        nocache_headers();
    }

    /**
     * WordPress would send a region path back to the page itself.
     *
     * @since  1.0.0
     * @param  string|false $url Where WordPress would redirect to.
     * @return string|false
     */
    public function redirect_canonical( $url ) {
        // Only on the region page: the query argument alone, on any other address, leaves the redirect alone.
        return '' !== (string) get_query_var( self::QUERY_VAR ) && $this->active() && (int) get_queried_object_id() === $this->page_id() ? false : $url;
    }

    /**
     * A region's name for a title: the state with its country, a county with its state.
     *
     * @since  1.0.0
     * @param  string $id A region ID.
     * @return string
     */
    public function label( $id ) {
        $chain  = self::chain( $id );
        $names  = [];
        $parent = 'world';

        foreach ( $chain as $region ) {
            $children = $this->children( $parent );
            $names[]  = isset( $children[ $region ] ) ? (string) $children[ $region ] : $region;
            $parent   = $region;
        }

        $names = array_slice( array_reverse( $names ), 0, 2 );

        /**
         * Filters a region page's name in its title.
         *
         * @since 1.0.0
         * @param string $label The region's name, with the region above it.
         * @param string $id    The region ID.
         */
        return (string) apply_filters( 'wpsl_region_maps_region_label', implode( ', ', $names ), $id );
    }

    /**
     * The region's name before a title.
     *
     * @since  1.0.0
     * @param  string $title The page's title.
     * @return string
     */
    private function with_region( $title ) {
        return sprintf( self::title_format(), $this->label( $this->current ), $title );
    }

    /**
     * The page's title without a region, for the script to put a region
     * before when the map changes level.
     *
     * @since  1.0.0
     * @return string Plain text.
     */
    public function base_title() {
        $current       = $this->current;
        $this->current = null;
        $title         = wp_get_document_title();
        $this->current = $current;

        return html_entity_decode( $title, ENT_QUOTES, get_bloginfo( 'charset' ) );
    }

    /**
     * How a region goes before the page's title: "%1$s – %2$s".
     *
     * @since  1.0.0
     * @return string
     */
    public static function title_format() {
        /* translators: 1: a region's name, such as "New South Wales, Australia", 2: the page's title */
        return _x( '%1$s – %2$s', 'region page title', 'easyregions-store-locator-maps' );
    }

    /**
     * A shown region's name for the title, or '' where the map starts.
     *
     * @since  1.0.0
     * @param  string $shown The region the map shows: 'world', a group or a region ID.
     * @return string
     */
    public function title_label( $shown ) {
        if ( '' === Attributes::region_id( $shown ) || Region_Groups::is_group( $shown ) || 'world' === $shown ) {
            return '';
        }

        return $this->plugin->renderer()->resolve( $this->atts(), '' )['current'] === $shown ? '' : $this->label( $shown );
    }

    /**
     * The document title of a region page.
     *
     * @since  1.0.0
     * @param  array $parts The title's parts.
     * @return array
     */
    public function title_parts( $parts ) {
        if ( null !== $this->current && isset( $parts['title'] ) ) {
            $parts['title'] = $this->with_region( $parts['title'] );
        }

        return $parts;
    }

    /**
     * The title Yoast SEO and Rank Math print.
     *
     * @since  1.0.0
     * @param  string $title Their title.
     * @return string
     */
    public function title( $title ) {
        return null !== $this->current && is_string( $title ) && '' !== $title ? $this->with_region( $title ) : $title;
    }

    /**
     * The canonical link of a region page: its own clean URL, not the page's.
     *
     * @since  1.0.0
     * @param  string   $url  The canonical URL.
     * @param  \WP_Post $post The post.
     * @return string
     */
    public function canonical_url( $url, $post = null ) {
        if ( null === $this->current || ! $post || (int) $post->ID !== $this->page_id() ) {
            return $url;
        }

        $clean = $this->region_url( $this->current );

        return null === $clean ? $url : $clean;
    }

    /**
     * The canonical link Yoast SEO and Rank Math print.
     *
     * @since  1.0.0
     * @param  string $url Their canonical URL.
     * @return string
     */
    public function canonical( $url ) {
        if ( null === $this->current ) {
            return $url;
        }

        $clean = $this->region_url( $this->current );

        return null === $clean ? $url : $clean;
    }

    /**
     * The regions with stores, with their clean URLs, for the sitemap: the
     * countries and states the region page's map shows.
     *
     * @since  1.0.0
     * @return string[] URLs.
     */
    public function sitemap_urls() {
        if ( ! $this->active() ) {
            return [];
        }

        $categories = $this->atts()['category'];
        $urls       = [];

        // Where the map starts is the page itself, already in the pages sitemap: its own path redirects there.
        $start = (string) $this->plugin->renderer()->resolve( $this->atts(), '' )['current'];

        foreach ( [ 'country', 'admin1' ] as $level ) {
            foreach ( array_keys( $this->plugin->counts()->get( $level, $categories ) ) as $id ) {
                $id = (string) $id;

                if ( $id === $start || ! $this->shows( $id ) ) {
                    continue;
                }

                $url = $this->region_url( $id );

                if ( null !== $url && null !== $this->path( $id ) && [] !== $this->path( $id ) ) {
                    $urls[ $id ] = $url;
                }
            }
        }

        ksort( $urls, SORT_STRING );

        return array_values( $urls );
    }

    /**
     * Add the region pages to WordPress's sitemap.
     *
     * @since  1.0.0
     * @param  \WP_Sitemaps $sitemaps The sitemaps.
     * @return void
     */
    public function sitemap( $sitemaps ) {
        if ( $this->active() && class_exists( 'WP_Sitemaps_Provider' ) ) {
            $sitemaps->registry->add_provider( Region_Sitemap::NAME, new Region_Sitemap( $this ) );
        }
    }
}
