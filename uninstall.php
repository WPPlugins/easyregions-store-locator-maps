<?php
/**
 * Runs when EasyRegions is deleted on the Plugins screen.
 *
 * WP Store Locator Pro runs the same engine on the same data. While it is
 * active, it has already defined WPSL_REGION_MAPS_VERSION, and nothing is
 * removed.
 *
 * @author Tijmen Smit
 * @since  1.0.0
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

if ( defined( 'WPSL_REGION_MAPS_VERSION' ) ) {
    return;
}

require_once __DIR__ . '/includes/core/class-uninstaller.php';

\WPSL\Region_Maps\Core\Uninstaller::run();
