<?php
/**
 * Uninstall: removes this plugin's settings, OAuth client secret, Google
 * token, queue and per-post sync records, and revokes the Google grant.
 * It does NOT delete any Google Docs: they stay in the Drive folder.
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Revoke the grant at Google when there is one (the only remote call here).
$dknm_gdocs_token = get_option( 'dknm_gdocs_token', array() );
if ( is_array( $dknm_gdocs_token ) && ! empty( $dknm_gdocs_token['refresh_token'] ) ) {
	wp_remote_post(
		'https://oauth2.googleapis.com/revoke',
		array(
			'timeout' => 10,
			'body'    => array( 'token' => (string) $dknm_gdocs_token['refresh_token'] ),
		)
	);
}

foreach ( array( 'dknm_gdocs_settings', 'dknm_gdocs_client_secret', 'dknm_gdocs_token', 'dknm_gdocs_doc_header', 'dknm_gdocs_schema', 'dknm_gdocs_log', 'dknm_gdocs_lock', 'dknm_gdocs_paused', 'dknm_gdocs_run', 'dknm_gdocs_orphans' ) as $dknm_gdocs_opt ) {
	delete_option( $dknm_gdocs_opt );
}
delete_transient( 'dknm_gdocs_access_token' );
wp_clear_scheduled_hook( 'dknm_gdocs_process_queue' );
wp_clear_scheduled_hook( 'dknm_gdocs_process_queue', array( 'kick' ) );

global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall.
// Per-user OAuth state and flash-message transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_dknm\\_gdocs\\_%' OR option_name LIKE '\\_transient\\_timeout\\_dknm\\_gdocs\\_%'" );
// Per-post sync records.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_dknm\\_gdocs\\_%'" );
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
wp_cache_flush();
