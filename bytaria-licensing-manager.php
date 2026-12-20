<?php
/**
 * Plugin Name: Bytaria Licensing Manager
 * Description: Independent, self-hosted software license management. No WooCommerce or third-party licensing service required.
 * Version: 1.0.1
 * Author: Bytaria
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: bytaria-licensing-manager
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/core.php';
require_once __DIR__ . '/includes/data.php';
require_once __DIR__ . '/includes/recovery.php';
require_once __DIR__ . '/includes/backup.php';
require_once __DIR__ . '/includes/backup-admin.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/integration.php';

register_activation_hook( __FILE__, array( 'BLMF_Core', 'activate' ) );
register_deactivation_hook(
	__FILE__,
	static function ( $network ) {
		BLMF_Core::each_site(
			$network,
			static function () {
				wp_clear_scheduled_hook( 'blmf_prune_audit' );
				wp_clear_scheduled_hook( 'blmf_continue_prune' );
				wp_clear_scheduled_hook( 'blmf_network_provision' );
				wp_clear_scheduled_hook( 'blmf_site_provision' );
			}
		);
	}
);
add_action(
	'wp_initialize_site',
	static function ( $site ) {
		$plugins = (array) get_network_option( (int) $site->site_id, 'active_sitewide_plugins', array() );
		if ( isset( $plugins[ plugin_basename( __FILE__ ) ] ) ) {
			switch_to_blog( (int) $site->blog_id );
			try {
				if ( ! BLMF_Core::install() && ! wp_next_scheduled( 'blmf_site_provision' ) ) {
					wp_schedule_single_event( time() + 60, 'blmf_site_provision' );
				}
			} finally {
				restore_current_blog();
			}
		}
	},
	20
);
add_filter( 'wpmu_drop_tables', array( 'BLMF_Data', 'dropped_tables' ), 10, 2 );
add_action( 'blmf_network_provision', array( 'BLMF_Core', 'provision_network' ) );
add_action(
	'blmf_site_provision',
	static function () {
		if ( ! BLMF_Core::install() && ! wp_next_scheduled( 'blmf_site_provision' ) ) {
			wp_schedule_single_event( time() + 300, 'blmf_site_provision' );
		}
	}
);
add_action( 'blmf_continue_prune', array( 'BLMF_Data', 'prune' ) );
add_action( 'blmf_prune_audit', array( 'BLMF_Data', 'prune' ) );
add_action( 'rest_api_init', array( 'BLMF_Core', 'routes' ) );
add_filter( 'rest_pre_dispatch', array( 'BLMF_Core', 'guard_transport' ), 10, 3 );
add_filter( 'rest_post_dispatch', array( 'BLMF_Core', 'no_cache' ), 10, 3 );
add_action( 'admin_menu', array( 'BLMF_Admin', 'menu' ) );
// Send private, no-store headers before rendering any BLM dashboard view.
add_action( 'load-toplevel_page_blmf', array( 'BLMF_Data', 'private_headers' ) );
add_action( 'admin_post_blmf_action', array( 'BLMF_Admin', 'handle' ) );
add_action( 'admin_post_blmf_integration_export', array( 'BLMF_Integration', 'download' ) );
add_action( 'admin_init', array( 'BLMF_Data', 'privacy' ) );
add_action(
	'admin_init',
	static function () {
		if ( ! is_multisite() || ! current_user_can( 'manage_network_plugins' ) || (int) get_main_site_id() !== get_current_blog_id() ) {
			return;
		}
		$active = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( isset( $active[ plugin_basename( __FILE__ ) ] ) && BLMF_Core::SCHEMA !== get_option( 'blmf_provision_epoch' ) ) {
			update_option( 'blmf_provision_cursor', 0, false );
			if ( wp_next_scheduled( 'blmf_network_provision' ) || wp_schedule_single_event( time() + 5, 'blmf_network_provision' ) ) {
				update_option( 'blmf_provision_epoch', BLMF_Core::SCHEMA, false );
			}
		}
	}
);
add_action(
	'admin_enqueue_scripts',
	static function ( $hook ) {
		if ( 'toplevel_page_blmf' === $hook ) {
			wp_enqueue_style( 'blmf-fusion', plugins_url( 'assets/fusion.css', __FILE__ ), array(), '1.0.1' );
			wp_enqueue_script( 'blmf-recovery-feedback', plugins_url( 'assets/recovery-feedback.js', __FILE__ ), array(), '1.0.1', true );
			wp_enqueue_script( 'blmf-integration-copy', plugins_url( 'assets/integration-copy.js', __FILE__ ), array(), '1.0.1', true );
			wp_enqueue_script( 'blmf-integration-resume', plugins_url( 'assets/integration-resume.js', __FILE__ ), array(), '1.0.1', true );
		}
	}
);

/** Scope the licensing workspace palette to its own WordPress admin screen. */
add_filter(
	'admin_body_class',
	static function ( $classes ) {
		$screen = get_current_screen();
		if ( ! $screen || 'toplevel_page_blmf' !== $screen->id ) {
			return $classes;
		}
		$appearance = get_user_option( 'blmf_appearance', get_current_user_id() );
		if ( ! in_array( $appearance, array( 'light', 'dark', 'system' ), true ) ) {
			$appearance = 'system';
		}
		return $classes . ' blmf-admin-screen blmf-admin-theme-' . $appearance;
	}
);
