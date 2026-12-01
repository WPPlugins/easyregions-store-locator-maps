<?php
/**
 * Plugin Name:       EasyRegions – Store Locator Maps
 * Plugin URI:        https://wpstorelocator.co/add-ons/easyregions/?utm_source=wpsl-region-maps&utm_medium=wp-admin&utm_campaign=plugins-page
 * Description:       Interactive world, country and state maps of your WP Store Locator stores, shaded by how many stores each region has.
 * Version:           1.0.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Requires Plugins:  wp-store-locator
 * Author:            WP Store Locator
 * Author URI:        https://wpstorelocator.co/?utm_source=wpsl-region-maps&utm_medium=wp-admin&utm_campaign=plugins-page
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       easyregions-store-locator-maps
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'WPSL_REGION_MAPS_PLUGIN_FILE', __FILE__ );

/**
 * Boot the region map engine, unless another copy already runs.
 *
 * @since  1.0.0
 * @return void
 */
function wpsl_region_maps_boot() {
    if ( ! has_filter( 'plugin_row_meta', 'wpsl_region_maps_row_links' ) ) {
        add_filter( 'plugin_row_meta', 'wpsl_region_maps_row_links', 10, 2 );
    }

    if ( defined( 'WPSL_REGION_MAPS_VERSION' ) ) {
        add_filter( 'plugin_row_meta', 'wpsl_region_maps_row_meta', 10, 2 );
        return;
    }

    if ( ! class_exists( \WPSL\Region_Maps\Core\Plugin::class, false ) ) {
        require_once __DIR__ . '/includes/core/class-plugin.php';
    }

    \WPSL\Region_Maps\Core\Plugin::boot( __DIR__ . '/', plugin_dir_url( __FILE__ ) );
}

add_action( 'plugins_loaded', 'wpsl_region_maps_boot', 20 );

/**
 * Forget the state the stores were tagged for, so activating again tags the
 * stores that changed while the plugin was off.
 *
 * @since  1.0.0
 * @param  bool $network_wide Whether the plugin is deactivated for the whole network.
 * @return void
 */
function wpsl_region_maps_deactivate( $network_wide = false ) {
    $plugin_class = 'WPSL\Region_Maps\Core\Plugin';

    if ( ! class_exists( $plugin_class, false ) || ! $plugin_class::instance() || __DIR__ . '/' !== $plugin_class::instance()->dir() ) {
        return;
    }

    if ( ! $network_wide || ! is_multisite() ) {
        wpsl_region_maps_deactivate_site();
        return;
    }

    // Deactivated for the network: every site lets go of its state and its rule, except a site
    // that also activated the plugin itself, where it keeps running.
    foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $site_id ) {
        switch_to_blog( (int) $site_id );

        if ( ! in_array( plugin_basename( __FILE__ ), (array) get_option( 'active_plugins', [] ), true ) ) {
            wpsl_region_maps_deactivate_site();
        }

        restore_current_blog();
    }
}
register_deactivation_hook( __FILE__, 'wpsl_region_maps_deactivate' );

/**
 * What deactivating does on one site.
 *
 * @since  1.0.0
 * @return void
 */
function wpsl_region_maps_deactivate_site() {
    delete_option( \WPSL\Region_Maps\Core\Tag_Queue::STATE_OPTION );
    wp_clear_scheduled_hook( \WPSL\Region_Maps\Core\Tag_Queue::CRON_HOOK );

    // The region pages' rule goes with the plugin: WordPress builds the rules again, without it, on the next request.
    if ( get_option( \WPSL\Region_Maps\Frontend\Region_Urls::REWRITE_OPTION, '' ) ) {
        delete_option( \WPSL\Region_Maps\Frontend\Region_Urls::REWRITE_OPTION );
        delete_option( 'rewrite_rules' );
    }
}

/**
 * A Documentation link after "Visit plugin site".
 *
 * @since  1.0.0
 * @param  array  $meta The plugin row's meta links.
 * @param  string $file The plugin file of the row.
 * @return array
 */
function wpsl_region_maps_row_links( $meta, $file ) {
    if ( plugin_basename( WPSL_REGION_MAPS_PLUGIN_FILE ) === $file ) {
        $url    = add_query_arg(
            [
                'utm_source'   => 'wpsl-region-maps',
                'utm_medium'   => 'wp-admin',
                'utm_campaign' => 'plugins-page',
            ],
            'https://wpstorelocator.co/document/easyregions/'
        );
        $meta[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Documentation', 'easyregions-store-locator-maps' ) . '</a>';
    }

    return $meta;
}

/**
 * Tell the site owner this plugin isn't needed while Pro is active.
 *
 * @since  1.0.0
 * @param  array  $meta The plugin row's meta links.
 * @param  string $file The plugin file of the row.
 * @return array
 */
function wpsl_region_maps_row_meta( $meta, $file ) {
    if ( plugin_basename( WPSL_REGION_MAPS_PLUGIN_FILE ) === $file ) {
        $meta[] = '<strong>' . esc_html__( 'Region maps are included in WP Store Locator Pro. You can deactivate and delete this plugin.', 'easyregions-store-locator-maps' ) . '</strong>';
    }

    return $meta;
}
