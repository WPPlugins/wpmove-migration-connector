<?php
/**
 * Uninstall: remove what this plugin stored.
 *
 * The Lite only stores the "REST API visibility" choices. They are shared with
 * the Premium build (same option names), so they are kept while the Premium is
 * still installed — deleting the Lite after upgrading must not silently hide
 * taxonomies or content types the Premium relies on.
 *
 * @package WPMove_Migration_Connector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( file_exists( WP_PLUGIN_DIR . '/wpmove-migration-connector-premium/wpmove-migration-connector-premium.php' ) ) {
	return;
}

$wpmvc_site_ids = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( 0 );

foreach ( $wpmvc_site_ids as $wpmvc_site_id ) {
	if ( $wpmvc_site_id ) {
		switch_to_blog( $wpmvc_site_id );
	}
	delete_option( 'wpmvc_rest_exposed_taxonomies' );
	delete_option( 'wpmvc_rest_exposed_post_types' );
	if ( $wpmvc_site_id ) {
		restore_current_blog();
	}
}
