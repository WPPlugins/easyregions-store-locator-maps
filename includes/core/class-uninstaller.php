<?php
/**
 * Removes everything the region map engine stored: its options, the stores'
 * region meta, the cron event and the cached counts.
 *
 * Only uninstall.php runs this, and only while no other copy of the engine
 * (WP Store Locator Pro) is active.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

namespace WPSL\Region_Maps\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Uninstaller {

    /**
     * The options the engine stores.
     *
     * @since 1.0.0
     * @var   string[]
     */
    const OPTIONS = [ 'wpsl_region_maps', 'wpsl_region_queue', 'wpsl_region_data_version', 'wpsl_region_counts_ver', 'wpsl_region_maps_rewrite', 'wpsl_region_sweep', 'wpsl_region_tag_lock' ];

    /**
     * The store meta keys the engine writes.
     *
     * @since 1.0.0
     * @var   string[]
     */
    const META_KEYS = [ 'wpsl_region_country', 'wpsl_region_admin1', 'wpsl_region_admin2', 'wpsl_region_tagged' ];

    /**
     * Clean up the current site, or every site of a network.
     *
     * @since  1.0.0
     * @return void
     */
    public static function run() {
        if ( ! is_multisite() ) {
            self::run_for_site();
            self::remove_sample_data();
            return;
        }

        $site_ids = get_sites( [
            'fields'  => 'ids',
            'number'  => 0,
            'spam'    => 0,
            'deleted' => 0,
        ] );

        foreach ( $site_ids as $site_id ) {
            switch_to_blog( (int) $site_id );
            self::run_for_site();
            self::remove_sample_data();
            restore_current_blog();
        }
    }

    /**
     * Clean up the current site.
     *
     * @since  1.0.0
     * @return void
     */
    public static function run_for_site() {
        global $wpdb;

        // The region pages' rule goes when the plugin is deactivated. One that is still
        // saved ( deactivated on a request where the plugin hadn't started ) goes now:
        // WordPress builds its rules again, without it, on the next request.
        if ( get_option( 'wpsl_region_maps_rewrite' ) ) {
            delete_option( 'rewrite_rules' );
        }

        foreach ( self::OPTIONS as $option ) {
            delete_option( $option );
        }

        foreach ( self::META_KEYS as $key ) {
            delete_post_meta_by_key( $key );
        }

        wp_clear_scheduled_hook( 'wpsl_region_tag_batch' );

        $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wpsl\\_region\\_%' OR option_name LIKE '\\_transient\\_timeout\\_wpsl\\_region\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /**
     * The meta key that marks a sample store, and a category made for them.
     *
     * @since 1.0.0
     * @var   string
     */
    const SAMPLE_META = '_wpsl_region_sample';

    /**
     * The IDs of the sample stores on the current site, in every status,
     * the trash included.
     *
     * @since  1.0.0
     * @return int[]
     */
    public static function sample_ids() {
        return array_map( 'intval', get_posts( [
            'post_type'      => 'wpsl_stores',
            'post_status'    => array_values( get_post_stati() ),
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_key'       => self::SAMPLE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin only, on a click or on uninstall.
        ] ) );
    }

    /**
     * Remove the sample stores of the current site, and the categories made
     * for them that no post uses any more: they came with the plugin, so
     * they go with it. The site's own stores and categories stay. The
     * Sample data section's Remove button uses this too.
     *
     * @since  1.0.0
     * @return int How many sample stores were removed.
     */
    public static function remove_sample_data() {
        $ids = self::sample_ids();

        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            self::delete_sample_stores( $chunk );
        }

        self::remove_sample_terms();

        return count( $ids );
    }

    /**
     * Delete the categories made for the sample stores that no post uses
     * any more.
     *
     * @since  1.0.0
     * @return void
     */
    public static function remove_sample_terms() {
        global $wpdb;

        $terms = get_terms( [
            'taxonomy'   => 'wpsl_store_category',
            'hide_empty' => false,
            'meta_key'   => self::SAMPLE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin only, on a click or on uninstall.
        ] );

        foreach ( is_array( $terms ) ? $terms : [] as $term ) {
            // A term's count only holds published posts: a draft or private store of the site's own may still use it.
            $used = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d LIMIT 1", $term->term_taxonomy_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No core API tells whether any post, in any status, has a term.

            if ( ! $used ) {
                wp_delete_term( $term->term_id, 'wpsl_store_category' );
            }
        }
    }

    /**
     * Delete sample stores, with their revisions, in a few queries, the way
     * WP Store Locator's own bulk delete does: the delete hooks still fire
     * for every store, so its listeners and add-ons hear about each one,
     * around one transaction. One by one, a thousand took 40 seconds.
     *
     * Only posts that are sample stores are deleted, whatever IDs come in.
     * As in WP Store Locator, the "before" hooks fire before the
     * transaction, so they also fire for a delete that is rolled back.
     *
     * @since  1.0.0
     * @param  int[] $ids Sample store IDs.
     * @return void
     */
    public static function delete_sample_stores( $ids ) {
        global $wpdb;

        $ids = array_map( 'intval', (array) $ids );
        update_meta_cache( 'post', $ids );

        $posts = array_values( array_filter( array_map( 'get_post', $ids ), function ( $post ) {
            return $post && 'wpsl_stores' === $post->post_type && '' !== (string) get_post_meta( $post->ID, self::SAMPLE_META, true );
        } ) );

        if ( ! $posts ) {
            return;
        }

        $ids          = array_map( 'intval', wp_list_pluck( $posts, 'ID' ) );
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- The placeholder lists are built from %d; no core API deletes in bulk.

        // The categories they are in, to recount once they're gone, and their revisions, to go with them.
        $tt_ids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT tr.term_taxonomy_id FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'wpsl_store_category' AND tr.object_id IN ({$placeholders})", $ids ) );
        $revisions = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent IN ({$placeholders})", $ids ) ) );

        // phpcs:enable

        foreach ( $posts as $post ) {
            do_action( 'before_delete_post', $post->ID, $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress' own hook.
            do_action( 'delete_post', $post->ID, $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress' own hook.
        }

        $all = array_merge( $ids, $revisions );
        $in  = implode( ',', array_fill( 0, count( $all ), '%d' ) );

        $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control, no core API.

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- The placeholder lists are built from %d above.
        $done = false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})", $all ) );
        $done = $done && false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$placeholders})", $ids ) );
        $done = $done && false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})", $all ) );
        // phpcs:enable

        if ( ! $done ) {
            $wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control, no core API.
            return;
        }

        $wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control, no core API.

        foreach ( $all as $id ) {
            clean_post_cache( $id );
        }

        foreach ( $posts as $post ) {
            do_action( 'deleted_post', $post->ID, $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress' own hook.
            do_action( 'after_delete_post', $post->ID, $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress' own hook.
        }

        if ( $tt_ids ) {
            wp_update_term_count_now( array_map( 'intval', $tt_ids ), 'wpsl_store_category' );
        }
    }
}
