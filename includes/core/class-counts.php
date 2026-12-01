<?php
/**
 * Counts published stores per region on one level.
 *
 * Cached per request and in a versioned transient; tag, status, deletion,
 * password or category changes bump the version, and unknown categories are
 * dropped before building the key. With WPML or Polylang, each store counts
 * once as its published copy for the current language (matching Store_List).
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Counts {

    /**
     * Option holding the counts version.
     *
     * @since 1.0.0
     * @var   string
     */
    const VERSION_OPTION = 'wpsl_region_counts_ver';

    /**
     * Transient name prefix.
     *
     * @since 1.0.0
     * @var   string
     */
    const CACHE_PREFIX = 'wpsl_region_counts_';

    /**
     * WP Store Locator's translations service, or null to look it up when counting.
     *
     * @since 1.0.0
     * @var   object|null
     */
    private $i18n;

    /**
     * Counts read in this request: cache key => counts.
     *
     * @since 1.0.0
     * @var   array
     */
    private $request_cache = [];

    /**
     * Combinations of categories whose counts may be kept between requests:
     * those a page's own map asks for. 'a,b' => true.
     *
     * @since 1.0.0
     * @var   array
     */
    private $trusted = [];

    /**
     * Whether bump() wrote a new version in this request. Shared by every
     * instance: the version is one per site.
     *
     * @since 1.0.0
     * @var   bool
     */
    private static $bumped = false;

    /**
     * Whether a later bump() in this request still has to be written.
     *
     * @since 1.0.0
     * @var   bool
     */
    private static $pending = false;

    /**
     * The cache keys this request found or stored between requests.
     *
     * @since 1.0.0
     * @var   array
     */
    private $kept = [];

    /**
     * Which of some category slugs exist, looked up once per request:
     * 'a,b' => [ 'a' ]. Emptied by bump().
     *
     * @since 1.0.0
     * @var   array
     */
    private static $existing = [];

    /**
     * The stores' language copies, or null for WPML's or Polylang's own.
     *
     * @since 1.0.0
     * @var   Languages|null
     */
    private $languages;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param object|null    $i18n      WP Store Locator's translations service ( is_wpml_compatible() ),
     *                                  or null for wpsl_get_service( 'i18n' ).
     * @param Languages|null $languages The stores' language copies, or null for the site's own.
     */
    public function __construct( $i18n = null, $languages = null ) {
        $this->i18n      = $i18n;
        $this->languages = $languages;
    }

    /**
     * Register the hooks that bump the version.
     *
     * @since  1.0.0
     * @return void
     */
    public function register() {
        add_action( 'transition_post_status',     [ $this, 'status_changed' ], 10, 3 );
        add_action( 'post_updated',               [ $this, 'password_changed' ], 10, 3 );
        add_action( 'deleted_post',               [ $this, 'post_deleted' ], 10, 2 );
        add_action( 'set_object_terms',           [ $this, 'terms_set' ], 10, 4 );
        add_action( 'deleted_term_relationships', [ $this, 'terms_removed' ], 10, 3 );
        add_action( 'delete_term',                [ $this, 'term_changed' ], 10, 3 );
        add_action( 'edited_term',                [ $this, 'term_changed' ], 10, 3 );
    }

    /**
     * Bump when a store is published, unpublished or trashed.
     *
     * @since  1.0.0
     * @param  string   $new_status New status.
     * @param  string   $old_status Old status.
     * @param  \WP_Post $post       The post.
     * @return void
     */
    public function status_changed( $new_status, $old_status, $post ) {
        if ( $new_status !== $old_status && isset( $post->post_type ) && 'wpsl_stores' === $post->post_type ) {
            $this->bump();
        }
    }

    /**
     * Bump when a published store gets a password, or loses one: the
     * status stays the same, but a store with a password isn't counted.
     *
     * @since  1.0.0
     * @param  int      $post_id     The post ID.
     * @param  \WP_Post $post_after  The post as saved.
     * @param  \WP_Post $post_before The post before.
     * @return void
     */
    public function password_changed( $post_id, $post_after, $post_before ) {
        if ( isset( $post_after->post_type, $post_after->post_password, $post_before->post_password ) && 'wpsl_stores' === $post_after->post_type && $post_after->post_password !== $post_before->post_password ) {
            $this->bump();
        }
    }

    /**
     * Bump when a store is deleted.
     *
     * @since  1.0.0
     * @param  int           $post_id The post ID.
     * @param  \WP_Post|null $post    The post.
     * @return void
     */
    public function post_deleted( $post_id, $post = null ) {
        if ( isset( $post->post_type ) && 'wpsl_stores' === $post->post_type ) {
            $this->bump();
        }
    }

    /**
     * Bump when a store's categories change.
     *
     * @since  1.0.0
     * @param  int    $object_id The object ID.
     * @param  array  $terms     The terms.
     * @param  array  $tt_ids    The term taxonomy IDs.
     * @param  string $taxonomy  The taxonomy.
     * @return void
     */
    public function terms_set( $object_id, $terms, $tt_ids, $taxonomy ) {
        if ( 'wpsl_store_category' === $taxonomy ) {
            $this->bump();
        }
    }

    /**
     * Bump when a store loses a category without the rest being set again:
     * wp_remove_object_terms() fires no set_object_terms.
     *
     * @since  1.0.0
     * @param  int    $object_id The object ID.
     * @param  array  $tt_ids    The term taxonomy IDs removed.
     * @param  string $taxonomy  The taxonomy.
     * @return void
     */
    public function terms_removed( $object_id, $tt_ids, $taxonomy ) {
        if ( 'wpsl_store_category' === $taxonomy ) {
            $this->bump();
        }
    }

    /**
     * Bump when a store category is renamed or deleted: its slug no longer
     * matches the same stores.
     *
     * @since  1.0.0
     * @param  int    $term_id  The term ID.
     * @param  int    $tt_id    The term taxonomy ID.
     * @param  string $taxonomy The taxonomy.
     * @return void
     */
    public function term_changed( $term_id, $tt_id, $taxonomy ) {
        if ( 'wpsl_store_category' === $taxonomy ) {
            $this->bump();
        }
    }

    /**
     * Make every cached count stale.
     *
     * The first change in a request writes the new version at once, so other
     * requests stop reading the old counts. Later changes in the same request,
     * such as every other store of an import, are written once: before
     * anything reads the version again, or when the request ends. So no count
     * is cached under a version that a later change in this request belongs to.
     *
     * @since  1.0.0
     * @return void
     */
    public function bump() {
        self::$existing = [];

        if ( ! self::$bumped ) {
            self::$bumped = true;
            self::write_version();

            return;
        }

        if ( ! self::$pending ) {
            self::$pending = true;
            add_action( 'shutdown', [ __CLASS__, 'write_pending' ] );
        }
    }

    /**
     * Write a change bump() held back, if there is one.
     *
     * @since  1.0.0
     * @return void
     */
    public static function write_pending() {
        if ( self::$pending ) {
            self::$pending = false;
            self::write_version();
        }
    }

    /**
     * One step up for the version.
     *
     * @since  1.0.0
     * @return void
     */
    private static function write_version() {
        update_option( self::VERSION_OPTION, (int) get_option( self::VERSION_OPTION, 0 ) + 1, false );
    }

    /**
     * Let the counts of a combination of categories be kept between
     * requests. For the categories a page's own map has ( its shortcode or
     * block ), which the site's editors chose; never for categories from a
     * visitor's request, who could ask for any combination.
     *
     * @since  1.0.0
     * @param  string[] $categories Store category slugs.
     * @return void
     */
    public function trust( $categories ) {
        $this->trusted[ self::combination( $categories ) ] = true;
    }

    /**
     * Whether a page's own map has this combination of categories, see trust().
     *
     * @since  1.0.0
     * @param  string[] $categories Store category slugs.
     * @return bool
     */
    public function trusted( $categories ) {
        return isset( $this->trusted[ self::combination( $categories ) ] );
    }

    /**
     * Category slugs as one key: sanitized, without repeats, sorted.
     *
     * @since  1.0.0
     * @param  string[] $categories Store category slugs.
     * @return string
     */
    private static function combination( $categories ) {
        $categories = array_values( array_unique( array_filter( array_map( 'sanitize_title', (array) $categories ) ) ) );

        sort( $categories );

        return implode( ',', $categories );
    }

    /**
     * The counts version.
     *
     * @since  1.0.0
     * @return int
     */
    public function version() {
        self::write_pending();

        return (int) get_option( self::VERSION_OPTION, 0 );
    }

    /**
     * Published stores per region on one level.
     *
     * @since  1.0.0
     * @param  string   $level      'country', 'admin1' or 'admin2'.
     * @param  string[] $categories Store category slugs; empty for all stores.
     * @return array    Region ID => number of stores, sorted by ID.
     */
    public function get( $level, $categories = [] ) {
        if ( ! in_array( $level, [ 'country', 'admin1', 'admin2' ], true ) ) {
            return [];
        }

        $trusted    = isset( $this->trusted[ self::combination( $categories ) ] );
        $categories = array_values( array_unique( array_filter( array_map( 'sanitize_title', (array) $categories ) ) ) );

        // Categories that don't exist match no store. Leave them out of the
        // key, and cache nothing when none are left.
        if ( $categories ) {
            $categories = self::existing_categories( $categories );

            if ( ! $categories ) {
                return [];
            }
        }

        sort( $categories );

        // With WPML or Polylang each language counts its own copies; without them the language is ''.
        $key = self::CACHE_PREFIX . md5( wp_json_encode( [ $level, $categories, $this->version(), $this->languages()->current(), $this->languages()->show_originals() ] ) );

        /*
         * All stores and a single category are kept between requests, and so
         * is a combination a page's own map has ( see trust() ). Any other
         * combination can come from any visitor's request, so keeping each
         * would let them fill the options table: it only reads what a page
         * has kept.
         */
        $keep = count( $categories ) <= 1 || $trusted;

        if ( array_key_exists( $key, $this->request_cache ) ) {
            // Counted earlier in this request, before the page's map asked for it: kept from here on.
            if ( $keep && empty( $this->kept[ $key ] ) ) {
                set_transient( $key, $this->request_cache[ $key ], DAY_IN_SECONDS );
                $this->kept[ $key ] = true;
            }

            return $this->request_cache[ $key ];
        }

        $counts = get_transient( $key );

        if ( is_array( $counts ) ) {
            $this->kept[ $key ] = true;
        } else {
            $counts = $this->query( $level, $categories );

            if ( $keep ) {
                set_transient( $key, $counts, DAY_IN_SECONDS );
                $this->kept[ $key ] = true;
            }
        }

        $this->request_cache[ $key ] = $counts;

        return $counts;
    }

    /**
     * The store category slugs of $slugs that exist, in every language.
     *
     * @since  1.0.0
     * @param  string[] $slugs Sanitized slugs.
     * @return string[]
     */
    public static function existing_categories( $slugs ) {
        global $wpdb;

        $slugs = array_values( (array) $slugs );

        if ( ! $slugs ) {
            return [];
        }

        $memo = implode( ',', $slugs );

        if ( isset( self::$existing[ $memo ] ) ) {
            return self::$existing[ $memo ];
        }

        $found = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built with array_fill().
            "SELECT t.slug FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'wpsl_store_category'"
            . ' WHERE t.slug IN (' . implode( ',', array_fill( 0, count( $slugs ), '%s' ) ) . ')',
            $slugs
        ) );

        self::$existing[ $memo ] = array_values( array_intersect( $slugs, (array) $found ) );

        return self::$existing[ $memo ];
    }

    /**
     * The stores' language copies: the ones given, or the site's own.
     *
     * @since  1.0.0
     * @return Languages
     */
    public function languages() {
        if ( ! $this->languages instanceof Languages ) {
            $this->languages = new Languages();
        }

        return $this->languages;
    }

    /**
     * Resolve each store to the single published copy shown in the current
     * language (or the default/original copy when Languages::show_originals()
     * allows it), so translations never double-count or expose drafts.
     *
     * @since  1.0.0
     * @param  object|null    $i18n      Unused: kept for the callers' order of arguments.
     * @param  int[]          $ids       Store IDs, of any language.
     * @param  Languages|null $languages The stores' language copies, or null for the site's own.
     * @return array Store ID => the ID of its copy shown here, in the order of $ids;
     *               stores with no copy to show are left out.
     */
    public static function current_language_ids( $i18n, $ids, $languages = null ) {
        unset( $i18n );

        $languages = $languages instanceof Languages ? $languages : new Languages();
        $ids       = array_map( 'intval', (array) $ids );
        $found     = $languages->groups( $ids );
        $all       = [];

        foreach ( $found['groups'] as $group ) {
            $all = array_merge( $all, array_values( $group['copies'] ) );
        }

        // One query for every copy of every store, instead of one per copy below.
        if ( $all ) {
            _prime_post_caches( array_values( array_unique( $all ) ), false, false );
        }

        $shown = function ( $id ) {
            return $id && 'wpsl_stores' === get_post_type( $id ) && 'publish' === get_post_status( $id ) && '' === (string) get_post_field( 'post_password', $id );
        };

        $here     = $languages->current();
        $fallback = $languages->fallback();
        $pick     = [];

        foreach ( $found['groups'] as $key => $group ) {
            $candidates = [ isset( $group['copies'][ $here ] ) ? $group['copies'][ $here ] : 0 ];

            // A store without a language ( '' ) is shown in every language, as itself.
            if ( isset( $group['copies'][''] ) ) {
                $candidates[] = $group['copies'][''];
            }

            if ( $languages->show_originals() ) {
                $candidates[] = isset( $group['copies'][ $fallback ] ) ? $group['copies'][ $fallback ] : 0;
                $candidates[] = $group['original'];
            }

            $pick[ $key ] = 0;

            foreach ( $candidates as $candidate ) {
                if ( $shown( (int) $candidate ) ) {
                    $pick[ $key ] = (int) $candidate;
                    break;
                }
            }
        }

        $map = [];

        foreach ( $ids as $id ) {
            $copy = isset( $found['of'][ $id ], $pick[ $found['of'][ $id ] ] ) ? $pick[ $found['of'][ $id ] ] : 0;

            if ( $copy ) {
                $map[ $id ] = $copy;
            }
        }

        return $map;
    }

    /**
     * Count from the database. Without WPML the database counts; with WPML,
     * each store is counted once in PHP, the way WP Store Locator removes
     * translated duplicates.
     *
     * @since  1.0.0
     * @param  string   $level      'country', 'admin1' or 'admin2'.
     * @param  string[] $categories Store category slugs, sanitized; empty for all.
     * @return array    Region ID => number of stores, sorted by ID.
     */
    private function query( $level, $categories ) {
        global $wpdb;

        $i18n = $this->i18n;

        if ( null === $i18n && function_exists( 'wpsl_get_service' ) ) {
            $i18n = wpsl_get_service( 'i18n' );
        }
        $wpml = is_object( $i18n ) && method_exists( $i18n, 'is_wpml_compatible' ) && $i18n->is_wpml_compatible();

        $sql  = ( $wpml ? 'SELECT p.ID AS id, pm.meta_value AS region' : 'SELECT pm.meta_value AS region, COUNT( DISTINCT p.ID ) AS stores' )
            . " FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s";
        $args = [ 'wpsl_region_' . $level ];

        if ( $categories ) {
            $sql .= " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID"
                . " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'wpsl_store_category'"
                . " INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug IN (" . implode( ',', array_fill( 0, count( $categories ), '%s' ) ) . ')';
            $args = array_merge( $args, $categories );
        }

        $sql .= " WHERE p.post_type = 'wpsl_stores' AND p.post_status = 'publish' AND p.post_password = '' AND pm.meta_value <> ''";

        if ( ! $wpml ) {
            $rows   = $wpdb->get_results( $wpdb->prepare( $sql . ' GROUP BY pm.meta_value', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built with array_fill().
            $counts = [];

            foreach ( (array) $rows as $row ) {
                $counts[ $row->region ] = (int) $row->stores;
            }

            ksort( $counts );

            return $counts;
        }

        $rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built with array_fill().
        $copies = self::current_language_ids( $i18n, wp_list_pluck( (array) $rows, 'id' ), $this->languages );
        $seen   = [];
        $counts = [];

        foreach ( (array) $rows as $row ) {
            $id = isset( $copies[ (int) $row->id ] ) ? $copies[ (int) $row->id ] : 0;

            // A store in two matching categories, or translated, comes back twice.
            if ( ! $id || isset( $seen[ $id ] ) ) {
                continue;
            }

            $seen[ $id ]            = true;
            $counts[ $row->region ] = ( isset( $counts[ $row->region ] ) ? $counts[ $row->region ] : 0 ) + 1;
        }

        ksort( $counts );

        return $counts;
    }
}
