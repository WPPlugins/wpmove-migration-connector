<?php
/**
 * Plugin Name:       WPMove Migration Connector
 * Plugin URI:        https://wpmove.app/connector
 * Description:       Export and import WordPress posts, pages and custom post types as a portable file — free, offline, no account required.
 * Version:           2.0.5
 * Author:            WPMove
 * Author URI:        https://wpmove.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Text Domain:       wpmove-migration-connector
 * Domain Path:       /languages
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

// The premium add-on (WPMove Migration Connector Premium) bundles everything this
// free plugin does plus direct site-to-site migration. The two declare the same
// WPMVC_* classes, so they must never load together. If the premium build is
// active, this free plugin bails immediately and defines nothing — the premium
// deactivates this one on its own activation, this guard covers any race.
if ( wpmvc_lite_premium_is_active() ) {
	return;
}

define( 'WPMVC_VERSION', '2.0.5' );
define( 'WPMVC_FILE', __FILE__ );
define( 'WPMVC_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPMVC_URL', plugin_dir_url( __FILE__ ) );

// URL of the upgrade page the premium upsell points to. Filterable for staging.
if ( ! defined( 'WPMVC_UPGRADE_URL' ) ) {
	define( 'WPMVC_UPGRADE_URL', 'https://wpmove.app/why-upgrade/' );
}

/**
 * URL of the "why upgrade" page used by the premium upsell.
 */
function wpmvc_upgrade_url(): string {
	return (string) apply_filters( 'wpmvc_upgrade_url', WPMVC_UPGRADE_URL );
}

// WPMVC_Rewriter/WPMVC_Portable are only ever used from the admin AJAX
// handlers below (export/import) — is_admin() is true for admin-ajax.php
// requests too, so this doesn't skip loading them when actually needed,
// it just avoids the parse cost on every front-end page view.
if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-wpmvc-rewriter.php';
	require_once __DIR__ . '/includes/class-wpmvc-portable.php';
	require_once __DIR__ . '/includes/class-wpmvc-admin.php';
	new WPMVC_Admin();
}

/**
 * True when the premium build is active. Defined outside the guard above so it is
 * always available even when this file returns early.
 */
function wpmvc_lite_premium_is_active(): bool {
	$premium = 'wpmove-migration-connector-premium/wpmove-migration-connector-premium.php';

	// During plugin activation WordPress includes the activating plugin's bootstrap
	// while all currently-active plugins are already loaded. Detect that moment so
	// activating Premium when Lite is active doesn't cause a class-redeclaration
	// fatal — without blocking the case where Premium is merely installed on disk.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	if ( in_array( $action, array( 'activate', 'activate-selected' ), true ) ) {
		$plugins = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['plugin'] ) ) {
			$plugins[] = sanitize_text_field( wp_unslash( $_REQUEST['plugin'] ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['checked'] ) ) {
			$plugins = array_merge( $plugins, array_map( 'sanitize_text_field', (array) wp_unslash( $_REQUEST['checked'] ) ) );
		}
		if ( in_array( $premium, $plugins, true ) ) {
			return true;
		}
	}

	$active = (array) get_option( 'active_plugins', array() );
	if ( in_array( $premium, $active, true ) ) {
		return true;
	}
	if ( is_multisite() ) {
		$network = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( isset( $network[ $premium ] ) ) {
			return true;
		}
	}
	return false;
}
