<?php
/**
 * Fired when the WilderWoods AltText plugin is uninstalled/deleted by the user.
 *
 * This file deletes all plugin options from the database and scrubs any pending
 * background tasks from Action Scheduler, leaving the user's site completely clean.
 *
 * @package    WP_AI_Alt_Generator
 */

// SECURITY BARRICADE: If uninstall not called from WordPress core, exit immediately
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * 1. ACTION SCHEDULER SCRUB
 * Clear out any scheduled actions or tasks linked to our background processing hooks.
 * Note: Must match the exact ACTION_HOOK constant used in class-generator-worker.php
 */
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'wp_ai_alt_gen_process_async_image' );
}

/**
 * 2. DATABASE RECOVERY & WIPE LOGIC
 */
function wp_ai_alt_gen_purge_site_data() {
	// Delete plugin configuration settings
	delete_option( 'wp_ai_alt_gen_settings' );

	// Delete the account sync key and cached credit/connection state
	delete_option( 'altcraft_sync_key' );
	delete_option( 'altcraft_credit_balance' );
	delete_option( 'altcraft_license_status' );
	delete_transient( 'altcraft_credit_balance_cache' );
	delete_option( 'altcraft_consent_notice_dismissed' );
	delete_option( 'altcraft_account_initialized' );

	// Delete transients and background process state flags
	delete_transient( 'wp_ai_alt_gen_bulk_running' );
	delete_transient( 'wp_ai_alt_gen_bulk_status' );
	delete_option( 'wp_ai_alt_gen_bulk_queue' );
}

if ( is_multisite() ) {
	// Multi-site loopback safety track: Iterate and clean every database inside
	// the network grid. get_sites() is the modern, cached WP API for this —
	// it replaces a raw $wpdb query against wp_blogs directly.
	$altcraft_site_ids = get_sites( array( 'fields' => 'ids' ) );

	if ( ! empty( $altcraft_site_ids ) ) {
		foreach ( $altcraft_site_ids as $altcraft_site_id ) {
			switch_to_blog( $altcraft_site_id );
			wp_ai_alt_gen_purge_site_data();
			restore_current_blog();
		}
	}
} else {
	// Standard isolated single site cleanup sequence
	wp_ai_alt_gen_purge_site_data();
}
