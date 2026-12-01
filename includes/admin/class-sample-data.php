<?php
/**
 * Sample data: 500 real places on every continent ( museums, libraries,
 * theatres and universities ), added as WP Store Locator locations so a new
 * site can see the region map at work, and taken away again in one go.
 *
 * The names, addresses and coordinates come from Wikidata ( public domain,
 * CC0, see sample/LICENSE.txt ); the phone numbers and opening hours are
 * made up, see tools/build-sample-data.py. Every sample store, and every
 * category made for them, is marked, so removing them never touches the
 * site's own.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Admin;

use WPSL\Region_Maps\Core\Plugin;
use WPSL\Region_Maps\Core\Uninstaller;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Sample_Data {

    /**
     * The meta key that marks a sample store, and a category made for them.
     *
     * @since 1.0.0
     * @var   string
     */
    const META = Uninstaller::SAMPLE_META;

    /**
     * The store fields that say whose store it is. A sample store with one
     * of these changed, or with another name, has become a store of the
     * site: it loses its mark, so removing the samples leaves it alone.
     *
     * @since 1.0.0
     * @var   string[]
     */
    const OWN_META = [ 'wpsl_address', 'wpsl_address2', 'wpsl_city', 'wpsl_state', 'wpsl_zip', 'wpsl_phone', 'wpsl_email', 'wpsl_url' ];

    /**
     * The sample stores, in the plugin.
     *
     * @since 1.0.0
     * @var   string
     */
    const FILE = 'sample/stores.json';

    /**
     * Stores added per request when the Add button shows its progress.
     *
     * @since 1.0.0
     * @var   int
     */
    const BATCH = 100;

    /**
     * Stores removed per request when the Remove button shows its progress.
     *
     * @since 1.0.0
     * @var   int
     */
    const REMOVE_BATCH = 250;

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
     * Register the dashboard's hooks: adding and removing the samples.
     *
     * @since  1.0.0
     * @return void
     */
    public function register() {
        add_action( 'admin_post_wpsl_region_sample_add',    [ $this, 'handle_add' ] );
        add_action( 'admin_post_wpsl_region_sample_remove', [ $this, 'handle_remove' ] );
        add_action( 'wp_ajax_wpsl_region_sample_step',      [ $this, 'handle_step' ] );
    }

    /**
     * Register the hooks that see a sample store being made the site's own.
     * On every request, not only the dashboard's: the block editor saves a
     * store's title over the REST API, and imports and syncs run from cron.
     *
     * @since  1.0.0
     * @return void
     */
    public function register_edits() {
        // Adding the samples writes their rows straight to the database, so these only see later edits.
        add_action( 'post_updated',      [ $this, 'store_renamed' ], 10, 3 );
        add_action( 'updated_post_meta', [ $this, 'store_meta_changed' ], 10, 3 );
        // A detail the sample didn't have, such as an email address, is added, not updated; a cleared one is deleted.
        add_action( 'added_post_meta',   [ $this, 'store_meta_changed' ], 10, 3 );
        add_action( 'deleted_post_meta', [ $this, 'store_meta_changed' ], 10, 3 );
    }

    /**
     * A sample store that gets another name is the site's own from then on.
     *
     * @since  1.0.0
     * @param  int      $post_id The post ID.
     * @param  \WP_Post $after   The post as saved.
     * @param  \WP_Post $before  The post before.
     * @return void
     */
    public function store_renamed( $post_id, $after, $before ) {
        if ( isset( $after->post_type, $after->post_title, $before->post_title ) && 'wpsl_stores' === $after->post_type && $after->post_title !== $before->post_title ) {
            $this->keep( $post_id );
        }
    }

    /**
     * And so is one whose address or contact details change.
     *
     * @since  1.0.0
     * @param  int    $meta_id  The meta row.
     * @param  int    $post_id  The post ID.
     * @param  string $meta_key The meta key.
     * @return void
     */
    public function store_meta_changed( $meta_id, $post_id, $meta_key ) {
        if ( in_array( $meta_key, self::OWN_META, true ) ) {
            $this->keep( $post_id );
        }
    }

    /**
     * Take the sample mark off a store.
     *
     * @since  1.0.0
     * @param  int $post_id The store ID.
     * @return void
     */
    private function keep( $post_id ) {
        if ( '' !== (string) get_post_meta( $post_id, self::META, true ) ) {
            delete_post_meta( $post_id, self::META );
        }
    }

    /**
     * The sample stores in the file.
     *
     * @since  1.0.0
     * @return array[] One array per store, see tools/build-sample-data.py.
     */
    public function stores() {
        $file = $this->plugin->dir() . self::FILE;
        $data = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.

        return is_array( $data ) && isset( $data['stores'] ) && is_array( $data['stores'] ) ? $data['stores'] : [];
    }

    /**
     * The IDs of the sample stores on the site, in every status, the trash
     * included.
     *
     * @since  1.0.0
     * @return int[]
     */
    public function ids() {
        return Uninstaller::sample_ids();
    }

    /**
     * Add the sample stores, tag them, and refresh the counts. Does nothing
     * when they are already there.
     *
     * @since  1.0.0
     * @param  array[]|null $stores The stores to add; null for the ones in the file.
     * @return int How many were added.
     */
    public function add( $stores = null ) {
        if ( $this->ids() ) {
            return 0;
        }

        $added = $this->insert( null === $stores ? $this->stores() : $stores );
        $this->flush_store_cache();

        return $added;
    }

    /**
     * Add one batch of the sample stores: the Add button runs these one
     * after another to show its progress.
     *
     * @since  1.0.0
     * @param  int          $offset Where this batch starts: 0, BATCH, 2 * BATCH...
     * @param  array[]|null $stores The stores to add; null for the ones in the file.
     * @return array|null [ 'done' => stores handled so far, 'total' => all of them, 'finished' => bool ];
     *                    null when a first batch finds them already there.
     */
    public function add_batch( $offset, $stores = null ) {
        $stores = null === $stores ? $this->stores() : $stores;
        $total  = count( $stores );
        $offset = max( 0, (int) $offset );

        if ( 0 === $offset && $this->ids() ) {
            return null;
        }

        $this->insert( array_slice( $stores, $offset, self::BATCH ) );

        $done     = min( $total, $offset + self::BATCH );
        $finished = $done >= $total;

        if ( $finished ) {
            $this->flush_store_cache();
        }

        return [
            'done'     => $done,
            'total'    => $total,
            'finished' => $finished,
        ];
    }

    /**
     * Remove one batch of the sample stores; the last one also takes away
     * the categories made for them.
     *
     * @since  1.0.0
     * @return int How many sample stores are left.
     */
    public function remove_batch() {
        Uninstaller::delete_sample_stores( array_slice( $this->ids(), 0, self::REMOVE_BATCH ) );

        $left = count( $this->ids() );

        if ( ! $left ) {
            Uninstaller::remove_sample_terms();
            $this->plugin->counts()->bump();
            $this->flush_store_cache();
        }

        return $left;
    }

    /**
     * Add stores as sample stores and tag them.
     *
     * @since  1.0.0
     * @param  array[] $stores The stores to add.
     * @return int How many were added.
     */
    private function insert( $stores ) {
        $format = $this->hour_format();
        $terms  = [];
        $meta   = [];
        $links  = [];
        $added  = [];

        wp_defer_term_counting( true );

        foreach ( $stores as $store ) {
            $id = wp_insert_post( [
                'post_type'   => 'wpsl_stores',
                'post_status' => 'publish',
                'post_title'  => sanitize_text_field( $store['name'] ),
            ], true );

            if ( is_wp_error( $id ) || ! $id ) {
                continue;
            }

            // Collected and written in bulk below: thirteen update_post_meta() calls a store took 40 seconds for a thousand.
            $meta[] = [ $id, self::META, '1' ];

            foreach ( [ 'address', 'city', 'state', 'zip', 'country', 'country_iso', 'lat', 'lng', 'phone' ] as $key ) {
                if ( isset( $store[ $key ] ) && '' !== (string) $store[ $key ] ) {
                    $meta[] = [ $id, 'wpsl_' . $key, sanitize_text_field( (string) $store[ $key ] ) ];
                }
            }

            if ( ! empty( $store['url'] ) && '' !== esc_url_raw( $store['url'], [ 'http', 'https' ] ) ) {
                $meta[] = [ $id, 'wpsl_url', esc_url_raw( $store['url'], [ 'http', 'https' ] ) ];
            }

            if ( isset( $store['hours'] ) && is_array( $store['hours'] ) ) {
                $meta[] = [ $id, 'wpsl_hours', maybe_serialize( self::hours( $store['hours'], $format ) ) ];
            }

            if ( ! empty( $store['category'] ) ) {
                $name = sanitize_text_field( $store['category'] );

                if ( ! isset( $terms[ $name ] ) ) {
                    $terms[ $name ] = $this->term( $name );
                }

                if ( $terms[ $name ] ) {
                    $links[] = [ $id, $terms[ $name ] ];
                }
            }

            $added[] = (int) $id;
        }

        wp_defer_term_counting( false );

        $this->insert_meta( $meta );
        $this->insert_links( $links, array_values( array_filter( $terms ) ) );

        // Tag them now, so the map shows them right away.
        if ( $added ) {
            $queue = $this->plugin->queue();
            $queue->add( $added );

            // Unless another request is tagging right now: then that one, and the cron event after it, tag them.
            while ( $queue->ids() ) {
                $queue->run_batch();

                if ( $queue->busy() ) {
                    break;
                }
            }
        }

        return count( $added );
    }

    /**
     * Remove the sample stores, and the categories
     * made for them that no other store uses.
     *
     * @since  1.0.0
     * @return int How many were removed.
     */
    public function remove() {
        $removed = Uninstaller::remove_sample_data();

        $this->plugin->counts()->bump();
        $this->flush_store_cache();

        return $removed;
    }

    /**
     * Write the sample stores' meta in a few queries rather than one per
     * field. Their meta is new, so nothing is overwritten; the stores are
     * tagged by add() itself, which the meta hooks would otherwise ask for.
     *
     * @since  1.0.0
     * @param  array[] $rows [ post ID, meta key, meta value ] each, values already sanitized.
     * @return void
     */
    private function insert_meta( $rows ) {
        global $wpdb;

        foreach ( array_chunk( $rows, 500 ) as $chunk ) {
            $values = [];

            foreach ( $chunk as $row ) {
                $values[] = $wpdb->prepare( '( %d, %s, %s )', $row[0], $row[1], $row[2] );
            }

            $wpdb->query( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Each row is prepared above; a bulk insert has no core API.
        }

        foreach ( array_unique( array_column( $rows, 0 ) ) as $id ) {
            wp_cache_delete( (int) $id, 'post_meta' );
        }
    }

    /**
     * Put the sample stores in their categories in a few queries, then
     * recount those categories.
     *
     * @since  1.0.0
     * @param  array[] $links  [ post ID, term taxonomy ID ] each.
     * @param  int[]   $tt_ids The term taxonomy IDs used.
     * @return void
     */
    private function insert_links( $links, $tt_ids ) {
        global $wpdb;

        foreach ( array_chunk( $links, 500 ) as $chunk ) {
            $values = [];

            foreach ( $chunk as $link ) {
                $values[] = $wpdb->prepare( '( %d, %d, 0 )', $link[0], $link[1] );
            }

            $wpdb->query( "INSERT IGNORE INTO {$wpdb->term_relationships} ( object_id, term_taxonomy_id, term_order ) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Each row is prepared above; a bulk insert has no core API.
        }

        if ( $links ) {
            clean_object_term_cache( array_unique( array_column( $links, 0 ) ), 'wpsl_stores' );
        }

        if ( $tt_ids ) {
            wp_update_term_count_now( array_map( 'intval', $tt_ids ), 'wpsl_store_category' );
        }
    }

    /**
     * The Add button's request.
     *
     * @since  1.0.0
     * @return void
     */
    public function handle_add() {
        $this->check( 'wpsl_region_sample_add' );
        $this->raise_limits();

        $added = $this->add();

        wp_safe_redirect( self::back_url( $this->back(), $added ? 'added' : 'present' ) );
        exit;
    }

    /**
     * The Remove button's request.
     *
     * @since  1.0.0
     * @return void
     */
    public function handle_remove() {
        $this->check( 'wpsl_region_sample_remove' );
        $this->raise_limits();

        $this->remove();

        wp_safe_redirect( self::back_url( 'settings', 'removed' ) );
        exit;
    }

    /**
     * One batch of the Add or Remove button, when the page shows their
     * progress. Answers with the progress, and where to go once finished.
     *
     * @since  1.0.0
     * @return void
     */
    public function handle_step() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Picks the nonce action, checked right below.
        $task   = isset( $_POST['task'] ) && 'remove' === sanitize_key( wp_unslash( $_POST['task'] ) ) ? 'remove' : 'add';
        $action = 'wpsl_region_sample_' . $task;

        if ( ! $this->allowed( $action ) || ! check_ajax_referer( $action, '_wpnonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to change the sample data.', 'easyregions-store-locator-maps' ) ], 403 );
        }

        $this->raise_limits();

        if ( 'remove' === $task ) {
            $left = $this->remove_batch();

            wp_send_json_success( $this->finished_reply( [ 'left' => $left, 'finished' => 0 === $left ], 'settings', 'removed' ) );
        }

        $offset = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;
        $step   = $this->add_batch( $offset );

        if ( null === $step ) {
            wp_send_json_success( $this->finished_reply( [ 'finished' => true ], $this->back(), 'present' ) );
        }

        wp_send_json_success( $this->finished_reply( $step, $this->back(), 'added' ) );
    }

    /**
     * A batch's reply, with what comes next once the job is done: the
     * Sample data section's new contents to swap in on the Settings tab,
     * where the page stays as it is; a page to load on the Status tab,
     * whose map and counts all change.
     *
     * @since  1.0.0
     * @param  array  $reply  The batch's progress, with 'finished'.
     * @param  string $back   'settings' or 'status'.
     * @param  string $notice 'added', 'present' or 'removed'.
     * @return array
     */
    private function finished_reply( $reply, $back, $notice ) {
        $reply['redirect'] = self::back_url( $back, $notice );

        if ( ! empty( $reply['finished'] ) && 'settings' === $back ) {
            $reply['html'] = ( new Page( $this->plugin ) )->sample_data_inside( $notice );
        }

        return $reply;
    }

    /**
     * Where the sample data buttons go back to: the Settings tab's Sample
     * data section, or the Status tab when its Try it button was used.
     *
     * @since  1.0.0
     * @param  string $tab    'settings' or 'status'.
     * @param  string $notice What happened, for the Settings tab's notice.
     * @return string
     */
    public static function back_url( $tab, $notice ) {
        if ( 'status' === $tab ) {
            return Page::url( 'status' );
        }

        return Page::url( 'settings', [ 'sample' => $notice ] ) . '#wpsl-region-sample-data';
    }

    /**
     * The tab the request came from.
     *
     * @since  1.0.0
     * @return string 'settings' or 'status'.
     */
    private function back() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only picks where to go back to; the request is checked already.
        return isset( $_POST['back'] ) && 'status' === sanitize_key( wp_unslash( $_POST['back'] ) ) ? 'status' : 'settings';
    }

    /**
     * Whether the current user may add ( or remove ) the sample stores.
     *
     * @since  1.0.0
     * @param  string $action 'wpsl_region_sample_add' or 'wpsl_region_sample_remove'.
     * @return bool
     */
    public function allowed( $action ) {
        $caps = 'wpsl_region_sample_remove' === $action ? [ 'delete_published_stores', 'delete_others_stores' ] : [ 'publish_stores' ];

        return current_user_can( Page::CAPABILITY ) && count( $caps ) === count( array_filter( $caps, 'current_user_can' ) );
    }

    /**
     * Stop a request from someone who may not, or without its nonce.
     *
     * @since  1.0.0
     * @param  string $action The nonce action.
     * @return void
     */
    private function check( $action ) {
        if ( ! $this->allowed( $action ) ) {
            wp_die( esc_html__( 'You are not allowed to change the sample data.', 'easyregions-store-locator-maps' ), 403 );
        }

        check_admin_referer( $action );
    }

    /**
     * A thousand stores take a while on a slow host.
     *
     * @since  1.0.0
     * @return void
     */
    private function raise_limits() {
        if ( function_exists( 'set_time_limit' ) ) {
            set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A one-off import on a click.
        }

        wp_raise_memory_limit( 'admin' );
    }

    /**
     * The sample category of that name, made and marked when the site has
     * none; an existing category of the site is used as it is.
     *
     * @since  1.0.0
     * @param  string $name The category name.
     * @return int Its term taxonomy ID, 0 when it could not be made.
     */
    private function term( $name ) {
        $term = get_term_by( 'name', $name, 'wpsl_store_category' );

        if ( $term ) {
            return (int) $term->term_taxonomy_id;
        }

        $made = wp_insert_term( $name, 'wpsl_store_category' );

        if ( is_wp_error( $made ) ) {
            return 0;
        }

        update_term_meta( $made['term_id'], self::META, 1 );

        return (int) $made['term_taxonomy_id'];
    }

    /**
     * The opening hours in the format WP Store Locator stores them in: the
     * site's hour format, an empty list for a closed day.
     *
     * @since  1.0.0
     * @param  array  $hours  Day => [ 'HH:MM,HH:MM', ... ], in 24 hours.
     * @param  string $format 'g:i A' or 'H:i'.
     * @return array
     */
    public static function hours( $hours, $format ) {
        $clean = [];

        foreach ( [ 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ] as $day ) {
            $clean[ $day ] = [];

            foreach ( isset( $hours[ $day ] ) && is_array( $hours[ $day ] ) ? $hours[ $day ] : [] as $period ) {
                $times = explode( ',', (string) $period );

                if ( 2 === count( $times ) && preg_match( '/^\d{1,2}:\d{2}$/', $times[0] ) && preg_match( '/^\d{1,2}:\d{2}$/', $times[1] ) ) {
                    $clean[ $day ][] = gmdate( $format, strtotime( '2000-01-01 ' . $times[0] . ' UTC' ) ) . ',' . gmdate( $format, strtotime( '2000-01-01 ' . $times[1] . ' UTC' ) );
                }
            }
        }

        return $clean;
    }

    /**
     * The site's hour format, from WP Store Locator's editor settings.
     *
     * @since  1.0.0
     * @return string 'g:i A' or 'H:i'.
     */
    private function hour_format() {
        $setting = 24;

        if ( function_exists( 'wpsl_get_service' ) ) {
            $settings = wpsl_get_service( 'wpsl_settings' );
            $setting  = $settings && method_exists( $settings, 'get' ) ? $settings->get( 'editor', 'hour_format' ) : 24;
        }

        return 12 === (int) $setting ? 'g:i A' : 'H:i';
    }

    /**
     * Clear WP Store Locator's cached store lists, so the store locator
     * shows the change.
     *
     * @since  1.0.0
     * @return void
     */
    private function flush_store_cache() {
        if ( ! function_exists( 'wpsl_get_service' ) ) {
            return;
        }

        $utils = wpsl_get_service( 'system_utils' );

        if ( $utils && method_exists( $utils, 'flush_autoload_transients' ) ) {
            $utils->flush_autoload_transients();
        }
    }
}
