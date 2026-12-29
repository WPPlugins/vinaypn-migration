<?php
/**
 * Remove settings and temporary tables. Backup files are kept on purpose (they may be the
 * only copy of a site); delete wp-content/vinaypn-migration-backups yourself if you no longer need them.
 *
 * @package VinayPN_Migration
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'vpnm_settings', 'vpnm_receive_secret', 'vpnm_receive_expires', 'vpnm_incoming', 'vpnm_after_import', 'vpnm_last_import' ) as $vpnm_opt ) {
	delete_option( $vpnm_opt );
}
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'vpnm_upload_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
foreach ( array( 'vpnmt\\_%', 'vpnmb\\_%' ) as $vpnm_like ) {
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $vpnm_like ) ) as $vpnm_t ) { // phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $vpnm_t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

// Work files (they can hold a copy of the database) and unfinished transfers are not backups: remove them.
require_once __DIR__ . '/includes/class-vpnm-job.php';
VPNM_Job::rrmdir( VPNM_Storage::jobs_dir() );
foreach ( (array) glob( VPNM_Storage::dir() . '/*.part' ) as $vpnm_part ) {
	wp_delete_file( $vpnm_part );
}
wp_clear_scheduled_hook( 'vpnm_scheduled_backup' );
wp_clear_scheduled_hook( 'vpnm_daily_cleanup' );
