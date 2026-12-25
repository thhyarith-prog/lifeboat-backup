<?php
/**
 * Uninstall: only removes data when the user opted in (backups are precious).
 *
 * @package Lifeboat_Backup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The shared Prasat Digital dashboard's data (Premium key, last check, plan) goes with the last plugin of the family.
$prasat_others = array_filter(
	array_diff( array( 'bastion-security', 'lifeboat-backup', 'slipstream', 'compass', 'featherweight' ), array( basename( __DIR__ ) ) ),
	function ( $slug ) {
		return is_dir( WP_PLUGIN_DIR . '/' . $slug );
	}
);
if ( ! $prasat_others ) {
	foreach ( is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $prasat_site ) {
		if ( $prasat_site ) {
			switch_to_blog( $prasat_site );
		}
		foreach ( array( 'prasat_premium_key', 'prasat_ai_plan', 'prasat_ai_fixes', 'prasat_site_check', 'prasat_late' ) as $prasat_option ) {
			delete_option( $prasat_option );
		}
		if ( $prasat_site ) {
			restore_current_blog();
		}
	}
}

global $wpdb;
$lifeboat_sites  = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
$lifeboat_delete = false;
foreach ( $lifeboat_sites as $lifeboat_site ) {
	if ( $lifeboat_site ) {
		switch_to_blog( $lifeboat_site );
	}
	$lifeboat_settings = get_option( 'lifeboat_settings', array() );
	foreach ( array( 'lifeboat_tick', 'lifeboat_scheduled_full', 'lifeboat_scheduled_db', 'lifeboat_after_update' ) as $lifeboat_hook ) {
		wp_clear_scheduled_hook( $lifeboat_hook );
	}
	if ( ! empty( $lifeboat_settings['delete_on_uninstall'] ) ) {
		$lifeboat_delete = true;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'lifeboat\\_%'" ); // phpcs:ignore
	}
	if ( $lifeboat_site ) {
		restore_current_blog();
	}
}
if ( ! $lifeboat_delete ) {
	return;
}

foreach ( (array) glob( WP_CONTENT_DIR . '/lifeboat-backups-*', GLOB_ONLYDIR ) as $lifeboat_dir ) {
	$lifeboat_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $lifeboat_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $lifeboat_it as $lifeboat_f ) {
		$lifeboat_f->isDir() ? @rmdir( $lifeboat_f->getPathname() ) : @unlink( $lifeboat_f->getPathname() ); // phpcs:ignore
	}
	@rmdir( $lifeboat_dir ); // phpcs:ignore
}
