<?php
/**
 * Uninstall routine for Gather Grove Notion Sync.
 *
 * Runs only when the user deletes the plugin from the Plugins screen — not on
 * deactivate. Everything this plugin created in the database is removed here:
 * its options (current and legacy), its cached transients, and its activity-log
 * table.
 *
 * Deliberately NOT removed:
 *   - `actionscheduler_*` tables and rows. Action Scheduler is bundled by
 *     several Gather Grove plugins (and by WooCommerce and others); the tables
 *     are shared infrastructure, so dropping them here would break every other
 *     consumer on the site. Its own scheduled actions for this plugin's hooks
 *     are unscheduled below, which is the part we do own.
 *   - Anything inside Notion. Uninstalling removes the local sync record only;
 *     pages this plugin created in the user's workspace stay where they are.
 *
 * @package GatherGrove\NotionSync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Another copy of this plugin, in another folder, uses the same data: only the
// last one to be deleted may take it along.
require_once __DIR__ . '/vendor/gather-grove-core/gg-one-copy.php';
if ( GG_One_Copy::another_copy_installed( 'gather-grove-notion-sync' ) ) {
	return;
}

/**
 * Options written by the current schema (0.52.0+). Mirrors the OPTION_* constants
 * on GatherGrove\NotionSync\Plugin — kept as literals because the plugin's
 * classes are not loaded during uninstall.
 */
const GATHER_GROVE_NOTION_SYNC_UNINSTALL_OPTIONS = array(
	'gather_grove_notion_sync_token',
	'gather_grove_notion_sync_database_id',
	'gather_grove_notion_sync_form_mode',
	'gather_grove_notion_sync_selected_forms',
	'gather_grove_notion_sync_manual_form_ids',
	'gather_grove_notion_sync_shared_fields',
	'gather_grove_notion_sync_known_forms',
	'gather_grove_notion_sync_dedup_enabled',
	'gather_grove_notion_sync_dedup_key',
	'gather_grove_notion_sync_synced_submissions',
	'gather_grove_notion_sync_last_connection_test',
	'gather_grove_notion_sync_schema_version',
	'gather_grove_notion_sync_form_database_overrides',
	'gather_grove_notion_sync_column_renames',
	'gather_grove_notion_sync_column_renames_per_db',
	'gather_grove_notion_sync_form_field_overrides',
	'gather_grove_notion_sync_form_field_snapshots',
	'gather_grove_notion_sync_oauth_workspace',
	'gather_grove_notion_sync_onboarding_dismissed',
	'gather_grove_notion_sync_settings',
	'gather_grove_notion_sync_source_database',
	'gather_grove_notion_sync_source_disabled',
	'gather_grove_notion_sync_webhook_secret',
	'gather_grove_notion_sync_health',
);

/**
 * Pre-v5 option names. A site that never completed the v5 rename — or that
 * downgraded — can still be holding these, so they are cleaned up too.
 */
const GATHER_GROVE_NOTION_SYNC_UNINSTALL_LEGACY_OPTIONS = array(
	'notion_sync_token',
	'notion_sync_database_id',
	'notion_sync_form_mode',
	'notion_sync_selected_forms',
	'notion_sync_manual_form_ids',
	'notion_sync_shared_fields',
	'notion_sync_known_forms',
	'notion_sync_dedup_enabled',
	'notion_sync_dedup_key',
	'notion_sync_synced_submissions',
	'notion_sync_last_connection_test',
	'notion_sync_schema_version',
	'notion_sync_form_database_overrides',
	'notion_sync_column_renames',
	'notion_sync_column_renames_per_db',
	'notion_sync_form_field_overrides',
	'notion_sync_form_field_snapshots',
	'notion_sync_oauth_workspace',
);

/**
 * The name a current key had before 0.52.0, when every key carried the short
 * `gg_notion_sync_` prefix. Derived, not listed, so there is one list of keys
 * and an install that stopped between the two still ends up clean.
 *
 * @param string $name A current `gather_grove_notion_sync_*` name.
 * @return string
 */
function gather_grove_notion_sync_uninstall_pre_052_name( $name ) {
	return 'gg_' . substr( $name, strlen( 'gather_grove_' ) );
}

/**
 * Remove every trace of the plugin from the current site.
 *
 * Safe to call more than once, and safe on a site where the plugin never
 * finished installing.
 */
function gather_grove_notion_sync_uninstall_site() {
	global $wpdb;

	foreach ( GATHER_GROVE_NOTION_SYNC_UNINSTALL_OPTIONS as $option ) {
		delete_option( $option );
		delete_option( gather_grove_notion_sync_uninstall_pre_052_name( $option ) );
	}
	foreach ( GATHER_GROVE_NOTION_SYNC_UNINSTALL_LEGACY_OPTIONS as $option ) {
		delete_option( $option );
	}

	// Fixed-name caches.
	foreach ( array( 'gather_grove_notion_sync_schema_cache', 'gather_grove_notion_sync_form_definitions' ) as $transient ) {
		delete_transient( $transient );
		delete_transient( gather_grove_notion_sync_uninstall_pre_052_name( $transient ) );
	}

	/*
	 * Suffixed caches: the schema cache is keyed per Notion database and the
	 * OAuth state per login attempt, so the exact names aren't knowable here.
	 * Both families are matched by prefix against the options table, which is
	 * where transients live on an install with no persistent object cache.
	 * (With one, the values are already gone — a transient in object cache does
	 * not outlive the plugin.)
	 */
	$prefixes = array(
		'gather_grove_notion_sync_schema_cache_',
		'gather_grove_notion_sync_oauth_state_',
		'gather_grove_notion_sync_db_list_',
	);
	$prefixes = array_merge( $prefixes, array_map( 'gather_grove_notion_sync_uninstall_pre_052_name', $prefixes ) );

	foreach ( $prefixes as $prefix ) {
		$like = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup; no cache to prime and no API for prefix-matched transients.
		$names = $wpdb->get_col(
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like )
		);

		foreach ( (array) $names as $name ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
	}

	/*
	 * Action Scheduler actions this plugin queued. The function only exists if
	 * AS is loaded — during uninstall another plugin may well have loaded it,
	 * but nothing guarantees that, so this is best-effort. Any orphaned rows
	 * that survive are inert: AS skips actions whose hook has no listener, and
	 * prunes them on its own schedule.
	 */
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'gather_grove_notion_sync_retry', 'gather_grove_notion_sync_refresh_pages', 'gather_grove_notion_sync_email_changed' ) as $hook ) {
			as_unschedule_all_actions( $hook );
			as_unschedule_all_actions( gather_grove_notion_sync_uninstall_pre_052_name( $hook ) );
		}
		as_unschedule_all_actions( 'notion_sync_retry' );
	}

	// Pre-Action-Scheduler retry cron, in case an old install still holds it.
	wp_clear_scheduled_hook( 'notion_sync_retry_cron' );

	/*
	 * Dead-lettered jobs. `gg_core_dead_letters` belongs to gather-grove-core
	 * and is shared by every GG plugin on the site, so only this plugin's rows
	 * go — dropping the table would take the siblings' history with it.
	 *
	 * Core creates the table lazily, on the first job that actually dead-letters,
	 * so on most installs it does not exist at uninstall time. Checking first
	 * keeps that ordinary case from printing a database error under WP_DEBUG.
	 */
	$dead_letters = $wpdb->prefix . 'gg_core_dead_letters';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe before touching a shared core table.
	$dead_letters_exists = $wpdb->get_var(
		$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $dead_letters ) )
	);

	if ( $dead_letters_exists ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- shared core table; deleting only rows this plugin owns.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE hook IN (%s, %s, %s)',
				$dead_letters,
				'gather_grove_notion_sync_retry',
				gather_grove_notion_sync_uninstall_pre_052_name( 'gather_grove_notion_sync_retry' ),
				'notion_sync_retry'
			)
		);
	}

	/*
	 * Tables this plugin created. The activity log and the backfill's synced
	 * record are current; the retry-queue pair was retired in 0.34.4 when
	 * retries moved to Action Scheduler, and the un-prefixed names are pre-v5 —
	 * all of them are dropped so an install that stopped part-way through a
	 * migration still ends up clean.
	 */
	$tables = array(
		$wpdb->prefix . 'gg_notion_sync_log',
		$wpdb->prefix . 'notion_sync_log',
		$wpdb->prefix . 'gg_notion_sync_synced',
		$wpdb->prefix . 'gg_notion_sync_pages',
		$wpdb->prefix . 'gg_notion_sync_retry_queue',
		$wpdb->prefix . 'notion_sync_retry_queue',
	);

	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping tables this plugin created; no core API for it, and the names are built from $wpdb->prefix plus literals.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}
}

if ( is_multisite() ) {
	$gather_grove_notion_sync_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $gather_grove_notion_sync_sites as $gather_grove_notion_sync_site_id ) {
		switch_to_blog( $gather_grove_notion_sync_site_id );
		gather_grove_notion_sync_uninstall_site();
		restore_current_blog();
	}

	unset( $gather_grove_notion_sync_sites, $gather_grove_notion_sync_site_id );
} else {
	gather_grove_notion_sync_uninstall_site();
}
