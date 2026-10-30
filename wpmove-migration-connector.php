<?php
/**
 * Plugin Name:       WPMove Migration Connector
 * Plugin URI:        https://wpmove.app/connector
 * Description:       Export and import WordPress posts, pages and custom post types as a portable file — free, offline, no account required.
 * Version:           2.1.30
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

define( 'WPMVC_VERSION', '2.1.30' );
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

// Le récepteur meta sert des routes REST : chargé hors is_admin(), une requête
// REST n'étant pas une requête d'administration. C'est la seule partie de la Lite
// qui vit côté front — et c'est ce qui permet à un site gratuit d'être la CIBLE
// d'une migration complète pilotée depuis un site premium.
// Garde de redéclaration : la Lite et le Premium livrent ces deux classes à
// l'identique. L'exclusion mutuelle les empêche normalement d'être actifs
// ensemble, mais elle ne couvre PAS l'instant de l'activation — le plugin déjà
// chargé a déjà déclaré ses classes quand l'autre est inclus. Sans ce garde, ce
// bref recouvrement est un fatal de redéclaration.
if ( ! class_exists( 'WPMVC_Meta' ) ) {
	require_once __DIR__ . '/includes/class-wpmvc-meta.php';
}
if ( ! class_exists( 'WPMVC_Preflight' ) ) {
	require_once __DIR__ . '/includes/class-wpmvc-preflight.php';
}
// Écriture des commandes WooCommerce (lot C2), servie par le récepteur : même fichier que le Premium.
if ( ! class_exists( 'WPMVC_Order_Writer' ) ) {
	require_once __DIR__ . '/includes/class-wpmvc-order-writer.php';
}
if ( ! class_exists( 'WPMVC_Receiver' ) ) {
	require_once __DIR__ . '/includes/class-wpmvc-receiver.php';
	new WPMVC_Receiver();
}

// Doit se charger avant `init` (register_taxonomy_args s'applique au moment de
// l'enregistrement de chaque taxonomie), donc dans ce bloc inconditionnel et
// non sous is_admin(). Même garde de redéclaration que WPMVC_Receiver ci-dessus.
if ( ! class_exists( 'WPMVC_Rest_Exposure' ) ) {
	require_once __DIR__ . '/includes/class-wpmvc-rest-exposure.php';
	new WPMVC_Rest_Exposure();
}

// WPMVC_Rewriter/WPMVC_Portable are only ever used from the admin AJAX
// handlers below (export/import) — is_admin() is true for admin-ajax.php
// requests too, so this doesn't skip loading them when actually needed,
// it just avoids the parse cost on every front-end page view.
// Même jeu de classes pour `wp wpmove export|import` : sous WP-CLI, is_admin() est faux.
$wpmvc_cli = defined( 'WP_CLI' ) && WP_CLI;
if ( is_admin() || $wpmvc_cli ) {
	require_once __DIR__ . '/includes/class-wpmvc-rewriter.php';
	if ( ! class_exists( 'WPMVC_Site_Settings' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-site-settings.php';
	}
	// Menus (lot B) en mode fichier : mêmes fichiers que le Premium, d'où la garde.
	if ( ! class_exists( 'WPMVC_Rest' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-rest.php';
	}
	if ( ! class_exists( 'WPMVC_Menus' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-menus.php';
	}
	// Widgets (lot D4) en mode fichier : même classe que le Premium.
	if ( ! class_exists( 'WPMVC_Widgets' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-widgets.php';
	}
	// WooCommerce en mode fichier (lot W3) : mêmes classes que le Premium.
	if ( ! class_exists( 'WPMVC_Woo_Client' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-woo-client.php';
	}
	if ( ! class_exists( 'WPMVC_Woo' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-woo.php';
	}
	if ( ! class_exists( 'WPMVC_Woo_File_Client' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-woo-file-client.php';
	}
	// Auteurs en mode fichier (lot A2) : même résolveur que le Premium.
	if ( ! class_exists( 'WPMVC_Authors' ) ) {
		require_once __DIR__ . '/includes/class-wpmvc-authors.php';
	}
	require_once __DIR__ . '/includes/class-wpmvc-portable.php';
	require_once __DIR__ . '/includes/class-wpmvc-admin.php';
	new WPMVC_Admin();
}
if ( $wpmvc_cli ) {
	require_once __DIR__ . '/includes/class-wpmvc-cli.php';
	WP_CLI::add_command( 'wpmove', 'WPMVC_CLI' );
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
