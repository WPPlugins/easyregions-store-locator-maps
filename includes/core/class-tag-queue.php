<?php
/**
 * Keeps every store's region tags up to date.
 *
 * Stores whose coordinates change are queued at the end of the request, and
 * a WP-Cron event tags the queue in batches. A new data version or a change
 * of levels (WP Store Locator Pro switched on or off) queues every store.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Tag_Queue {

    /**
     * Option holding the IDs of the stores waiting to be tagged.
     *
     * @since 1.0.0
     * @var   string
     */
    const QUEUE_OPTION = 'wpsl_region_queue';

    /**
     * Option holding the state key the stores were last queued for.
     *
     * @since 1.0.0
     * @var   string
     */
    const STATE_OPTION = 'wpsl_region_data_version';

    /**
     * The cron event that tags one batch.
     *
     * @since 1.0.0
     * @var   string
     */
    const CRON_HOOK = 'wpsl_region_tag_batch';

    /**
     * Option holding when the stores were last swept for untagged ones: the
     * sweep runs at most once an hour. Autoloaded, so checking it on every
     * request costs no query.
     *
     * @since 1.0.0
     * @var   string
     */
    const SWEEP_OPTION = 'wpsl_region_sweep';

    /**
     * Stores tagged per batch.
     *
     * @since 1.0.0
     * @var   int
     */
    const BATCH_SIZE = 200;

    /**
     * Seconds one cron run may spend on batches before it leaves the rest to
     * the next event.
     *
     * @since 1.0.0
     * @var   int
     */
    const CRON_BUDGET = 20;

    /**
     * The option row that says a batch is being tagged, holding when it
     * started. One batch at a time: cron and the tagging notice would
     * otherwise tag the same stores, and each write back its copy of the
     * queue. Never autoloaded, and only read and written with SQL.
     *
     * @since 1.0.0
     * @var   string
     */
    const LOCK_OPTION = 'wpsl_region_tag_lock';

    /**
     * Seconds after which a lock counts as left behind by a request that
     * died, and is taken over. A batch takes a few seconds at most.
     *
     * @since 1.0.0
     * @var   int
     */
    const LOCK_TTL = 120;

    /**
     * The meta keys whose change makes a store be tagged again.
     *
     * @since 1.0.0
     * @var   string[]
     */
    const WATCHED_META = [ 'wpsl_lat', 'wpsl_lng' ];

    /**
     * Turns coordinates into region IDs.
     *
     * @since 1.0.0
     * @var   Tagger
     */
    private $tagger;

    /**
     * The bundled manifest, for the data version.
     *
     * @since 1.0.0
     * @var   Manifest
     */
    private $manifest;

    /**
     * Counts stores per region; bumped after each batch.
     *
     * @since 1.0.0
     * @var   Counts
     */
    private $counts;

    /**
     * Stores whose coordinates changed during this request: ID => true.
     *
     * @since 1.0.0
     * @var   array
     */
    private $changed = [];

    /**
     * Whether the last batch found another one running, see busy().
     *
     * @since 1.0.0
     * @var   bool
     */
    private $busy = false;

    /**
     * Class constructor.
     *
     * @since 1.0.0
     * @param Tagger   $tagger   Turns coordinates into region IDs.
     * @param Manifest $manifest The bundled manifest.
     * @param Counts   $counts   Counts stores per region.
     */
    public function __construct( Tagger $tagger, Manifest $manifest, Counts $counts ) {
        $this->tagger   = $tagger;
        $this->manifest = $manifest;
        $this->counts   = $counts;
    }

    /**
     * Register the hooks.
     *
     * @since  1.0.0
     * @return void
     */
    public function register() {
        add_action( 'added_post_meta',             [ $this, 'meta_changed' ], 10, 3 );
        add_action( 'updated_post_meta',           [ $this, 'meta_changed' ], 10, 3 );
        add_action( 'deleted_post_meta',           [ $this, 'meta_changed' ], 10, 3 );
        add_action( 'shutdown',                    [ $this, 'flush' ] );
        add_action( 'init',                        [ $this, 'maybe_queue_all' ], 20 );
        add_action( self::CRON_HOOK,               [ $this, 'run_cron' ] );
        add_action( 'wp_ajax_wpsl_region_tag_now', [ $this, 'ajax_tag_now' ] );
    }

    /**
     * What the stores are tagged against: the data version and the levels.
     *
     * @since  1.0.0
     * @return string e.g. "2026.1:country,admin1"
     */
    public function state_key() {
        return $this->manifest->data_version() . ':' . implode( ',', Plugin::levels() );
    }

    /**
     * Note a store whose coordinates changed, and take away its tagged marker
     * so it reads as waiting until it is tagged again.
     *
     * @since  1.0.0
     * @param  int|array $meta_ids  Meta ID(s), unused.
     * @param  int       $object_id The post ID.
     * @param  string    $meta_key  The meta key.
     * @return void
     */
    public function meta_changed( $meta_ids, $object_id, $meta_key ) {
        if ( in_array( $meta_key, self::WATCHED_META, true ) && 'wpsl_stores' === get_post_type( $object_id ) ) {
            $this->changed[ (int) $object_id ] = true;
            delete_post_meta( $object_id, 'wpsl_region_tagged' );
        }
    }

    /**
     * Queue the stores that changed during this request.
     *
     * @since  1.0.0
     * @return void
     */
    public function flush() {
        if ( $this->changed ) {
            $this->add( array_keys( $this->changed ) );
            $this->changed = [];
        }
    }

    /**
     * The queued store IDs.
     *
     * @since  1.0.0
     * @param  bool  $fresh Whether to bypass the object cache.
     * @return int[]
     */
    public function ids( $fresh = true ) {
        // Bypass the object cache before writes so we don't overwrite concurrent
        // updates (works because save() keeps this option non-autoloaded).
        if ( $fresh ) {
            wp_cache_delete( self::QUEUE_OPTION, 'options' );
        }

        return array_map( 'intval', (array) get_option( self::QUEUE_OPTION, [] ) );
    }

    /**
     * Save the queue. Never autoloaded, see ids().
     *
     * @since  1.0.0
     * @param  int[] $ids Store IDs.
     * @return void
     */
    private function save( $ids ) {
        update_option( self::QUEUE_OPTION, array_values( array_map( 'intval', (array) $ids ) ), false );
    }

    /**
     * Add stores to the queue and make sure a batch is scheduled.
     *
     * @since  1.0.0
     * @param  int[] $ids Store IDs.
     * @return void
     */
    public function add( $ids ) {
        $this->save( array_unique( array_merge( $this->ids(), array_map( 'intval', $ids ) ) ) );
        $this->schedule();
    }

    /**
     * Queue every store that isn't trashed, in every language.
     *
     * @since  1.0.0
     * @return void
     */
    public function queue_all() {
        global $wpdb;

        $ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'wpsl_stores' AND post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY ID ASC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        $this->save( $ids );
        $this->schedule();
    }

    /**
     * Queue the stores that aren't tagged for the current state key: never
     * tagged, tagged for another data version or levels, or changed while
     * nothing was watching. Stores already queued are queued again harmlessly.
     *
     * @since  1.0.0
     * @param  int $limit The most stores to queue.
     * @return int The number of stores queued.
     */
    public function queue_stale( $limit = 500 ) {
        global $wpdb;

        $ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s"
            . " WHERE p.post_type = 'wpsl_stores' AND p.post_status NOT IN ( 'trash', 'auto-draft' )"
            . " AND ( pm.meta_value IS NULL OR pm.meta_value <> %s ) ORDER BY p.ID ASC LIMIT %d",
            'wpsl_region_tagged',
            $this->state_key(),
            max( 1, (int) $limit )
        ) );

        if ( ! $ids ) {
            return 0;
        }

        $this->add( $ids );

        return count( $ids );
    }

    /**
     * Re-queue all stores if the data version or levels changed; otherwise
     * run hourly stale-store upkeep and cron recovery on admin/cron requests
     * only (visitor requests just check the autoloaded state key).
     *
     * @since  1.0.0
     * @return void
     */
    public function maybe_queue_all() {
        $key = $this->state_key();

        if ( get_option( self::STATE_OPTION ) !== $key ) {
            $this->queue_all();
            update_option( self::STATE_OPTION, $key, true );
            update_option( self::SWEEP_OPTION, time(), true );  // Everything was just queued.
        } elseif ( $this->does_upkeep() ) {
            if ( (int) get_option( self::SWEEP_OPTION, 0 ) <= time() - HOUR_IN_SECONDS ) {
                update_option( self::SWEEP_OPTION, time(), true );
                $this->queue_stale();
            }

            // A scheduled batch reads the queue itself; only a queue that lost its event needs a look here.
            if ( ! wp_next_scheduled( self::CRON_HOOK ) && $this->ids( false ) ) {
                $this->schedule();
            }
        }
    }

    /**
     * Whether this request looks after the queue: a dashboard page or a cron
     * run, never a visitor's page view or an AJAX call. The sweep is a query
     * over every store, and reading the queue is one too.
     *
     * @since  1.0.0
     * @return bool
     */
    private function does_upkeep() {
        return wp_doing_cron() || ( is_admin() && ! wp_doing_ajax() );
    }

    /**
     * Schedule a batch unless one is already scheduled.
     *
     * @since  1.0.0
     * @return void
     */
    public function schedule() {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_single_event( time(), self::CRON_HOOK );
        }
    }

    /**
     * Tag the next batch, and schedule another while stores remain.
     *
     * @since  1.0.0
     * @return int The number of stores still queued.
     */
    public function run_batch() {
        $this->busy = false;
        $queue      = $this->ids();

        if ( ! $queue ) {
            return 0;
        }

        // Another request is tagging: it takes these stores, this one waits.
        if ( ! $this->lock() ) {
            $this->busy = true;

            return count( $queue );
        }

        try {
            $queue = $this->ids(); // Again, now that no other batch can change it.
            $batch = array_splice( $queue, 0, self::BATCH_SIZE );

            // Save first, so a batch that fails halfway isn't retried forever.
            $this->save( $queue );

            // The stores and their meta in a few queries, not two for each store.
            _prime_post_caches( array_map( 'intval', $batch ), false, true );

            foreach ( $batch as $id ) {
                $this->tag_store( $id );
            }

            if ( $batch ) {
                $this->counts->bump();
            }
        } finally {
            $this->unlock();
        }

        // Stores saved while the batch ran were added to the queue: read it again.
        $left = count( $this->ids() );

        if ( $left ) {
            $this->schedule();
        }

        return $left;
    }

    /**
     * Whether the last run_batch() found another batch running and tagged nothing.
     *
     * @since  1.0.0
     * @return bool
     */
    public function busy() {
        return $this->busy;
    }

    /**
     * Take the lock: an INSERT that only one request can make, or the take-over
     * of a lock older than LOCK_TTL.
     *
     * @since  1.0.0
     * @return bool Whether this request has it.
     */
    private function lock() {
        global $wpdb;

        $now = time();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic lock: add_option() would overwrite the row.
        if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::LOCK_OPTION, (string) $now ) ) ) {
            return true;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only one request can update a stale value.
        return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) < %d", (string) $now, self::LOCK_OPTION, $now - self::LOCK_TTL ) );
    }

    /**
     * Let go of the lock.
     *
     * @since  1.0.0
     * @return void
     */
    private function unlock() {
        global $wpdb;

        $wpdb->delete( $wpdb->options, [ 'option_name' => self::LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /**
     * The cron event: tag batches until the queue is empty or the time budget
     * is used up. run_batch() schedules the next event for what remains.
     *
     * @since  1.0.0
     * @return int The number of stores still queued.
     */
    public function run_cron() {
        $deadline = microtime( true ) + self::CRON_BUDGET;

        do {
            $remaining = $this->run_batch();
        } while ( $remaining && ! $this->busy && microtime( true ) < $deadline );

        // Another request is tagging: its batch schedules the next event.
        if ( $this->busy ) {
            return $remaining;
        }

        if ( ! $remaining ) {
            // Nothing is left for the event the last batch scheduled.
            wp_clear_scheduled_hook( self::CRON_HOOK );
        }

        return $remaining;
    }

    /**
     * Tag one store and store the result in its meta.
     *
     * @since  1.0.0
     * @param  int $id The store ID.
     * @return void
     */
    public function tag_store( $id ) {
        if ( 'wpsl_stores' !== get_post_type( $id ) ) {
            return;
        }

        $lat  = get_post_meta( $id, 'wpsl_lat', true );
        $lng  = get_post_meta( $id, 'wpsl_lng', true );
        $tags = [ 'country' => '', 'admin1' => '', 'admin2' => '' ];

        if ( '' !== (string) $lat && '' !== (string) $lng ) {
            $tags = $this->tagger->tag( $lat, $lng, (string) get_post_meta( $id, 'wpsl_country_iso', true ) );

            // A map data file could not be read ( a half-finished update, a failed upload ): the store keeps
            // the region it has and stays untagged for this state, so the hourly sweep tries it again.
            if ( ! $this->tagger->complete() ) {
                return;
            }
        }

        foreach ( $tags as $level => $region ) {
            if ( '' === $region ) {
                delete_post_meta( $id, 'wpsl_region_' . $level );
            } else {
                update_post_meta( $id, 'wpsl_region_' . $level, $region );
            }
        }

        update_post_meta( $id, 'wpsl_region_tagged', $this->state_key() );
    }

    /**
     * The tagging notice on the admin screens: tag one batch and report
     * what's left.
     *
     * @since  1.0.0
     * @return void
     */
    public function ajax_tag_now() {
        check_ajax_referer( 'wpsl_region_tag_now', 'nonce' );

        if ( ! current_user_can( 'manage_wpsl_settings' ) ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to tag stores.', 'easyregions-store-locator-maps' ) ], 403 );
        }

        $remaining = $this->run_batch();

        // Busy: another request is tagging, so the notice waits a moment before it asks again.
        wp_send_json_success( [ 'remaining' => $remaining, 'busy' => $this->busy ] );
    }
}