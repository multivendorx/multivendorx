<?php
/**
 * Fired when CatalogX is uninstalled.
 *
 * Removes the usage-tracking state the shared MultivendorX Engagement Framework stores under
 * this plugin's id (VuloCloud connection, verification token, daily reporting cron,
 * activation/setup flags - see Engagement::uninstall_plugin_data()). No network request is
 * ever sent from here. Scoped strictly to usage-tracking state; it does not touch any other
 * CatalogX option, setting, or table, nor the framework's shared notice/campaign/consent
 * options other plugins using it still need.
 *
 * @package CatalogX
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/vendor/autoload.php';

if ( class_exists( \MultivendorX\Engagement\Engagement::class ) ) {
    \MultivendorX\Engagement\Engagement::uninstall_plugin_data( 'catalogx' );
}
