<?php
/**
 * Runs when the plugin is deleted in wp-admin (not on deactivation).
 * Removes the bot-log table, plugin options and the per-post meta it created.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'rt_aid_botlog' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared

foreach ( array(
	'rt_llms_settings',
	'rt_llms_cache_short',
	'rt_llms_cache_full',
	'rt_llms_lock',
	'rt_llms_last_run',
	'rt_llms_snapshot',
	'rt_llms_log',
	'rt_llms_refused',
	'_transient_rt_llms_build_failed',
	'_transient_timeout_rt_llms_build_failed',
	'rt_aid_robots',
	'rt_aid_botlog',
	'rt_aid_botlog_db',
) as $option ) {
	delete_option( $option );
}

foreach ( array( '_rt_llms_meta', '_rt_llms_exclude', '_rt_llms_featured' ) as $meta_key ) {
	delete_post_meta_by_key( $meta_key );
}

wp_clear_scheduled_hook( 'rt_llms_nightly' );
wp_clear_scheduled_hook( 'rt_llms_nightly_more' );
wp_clear_scheduled_hook( 'rt_aid_botlog_prune' );
