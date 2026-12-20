<?php
/**
 * Honor each site's explicit uninstall preference.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) || ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/core.php';
require_once __DIR__ . '/includes/data.php';

$blmf_cleanup_success = true;
BLMF_Core::each_site(
	is_multisite() ? 'all' : false,
	static function () use ( &$blmf_cleanup_success ) {
		wp_clear_scheduled_hook( 'blmf_network_provision' );
		wp_clear_scheduled_hook( 'blmf_site_provision' );
		delete_option( 'blmf_provision_cursor' );
		delete_option( 'blmf_provision_epoch' );
		delete_option( 'blmf_provision_failed_site' );
		if ( ! BLMF_Data::remove_site_data() ) {
			$blmf_cleanup_success = false;
		}
	}
);
if ( ! $blmf_cleanup_success ) {
	wp_die( esc_html__( 'Licensing data cleanup was interrupted. Correct the database issue and retry uninstall.', 'bytaria-licensing-manager' ), '', array( 'response' => 500 ) );
}
