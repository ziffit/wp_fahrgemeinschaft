<?php
/**
 * Uninstall cleanup.
 *
 * Removing the plugin removes its data: all six tables are dropped, so every
 * work service, ride, member, registration, token and mail text is gone for good.
 * Export anything you still need before deleting the plugin.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'ad_daily_cleanup' );

if ( class_exists( 'AD_Schema' ) ) {
	AD_Schema::drop();
} else {
	// The plugin files are already gone at this point, so the table names are
	// rebuilt from the table prefix.
	global $wpdb;

	foreach ( array( 'ad_rides', 'ad_event_member_tokens', 'ad_event_members', 'ad_events', 'ad_members', 'ad_mail_templates' ) as $tabelle ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS `%s`', $wpdb->prefix . $tabelle ) );
	}

	delete_option( 'ad_schema_version' );
}

delete_option( defined( 'AD_STATS_OPTION' ) ? AD_STATS_OPTION : 'ad_daily_statistics' );
delete_option( defined( 'AD_CLEANUP_OPTION' ) ? AD_CLEANUP_OPTION : 'ad_last_cleanup' );
delete_option( defined( 'AD_SETTINGS_OPTION' ) ? AD_SETTINGS_OPTION : 'ad_settings' );
