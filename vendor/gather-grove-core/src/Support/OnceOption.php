<?php
/**
 * An option row that exactly one request can create.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * "Has this already happened?", answered once even when two requests ask at
 * the same moment.
 *
 * 🚨 **Not `add_option()`.** It checks first and then runs `INSERT … ON
 * DUPLICATE KEY UPDATE`. When two requests both pass the check, the second
 * one's update also counts as success if its value differs (a time, say), or
 * if the site connects with MYSQLI_CLIENT_FOUND_ROWS. `INSERT IGNORE` lets
 * the database decide, and the affected-row count says who won.
 */
final class OnceOption {

	/**
	 * Create the option if nobody has yet.
	 *
	 * Fails closed: a database error answers false, the same as losing.
	 *
	 * @param string $name  Option name. Written with autoload off.
	 * @param string $value Value to store.
	 * @return bool True for the one caller that created the row.
	 */
	public static function claim( string $name, string $value ): bool {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'query' ) ) {
			// No database handle (unit tests, odd bootstraps): the options API.
			return add_option( $name, $value, '', false );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- first-writer-wins insert; add_option() lets both racers win (see above).
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$wpdb->options,
				$name,
				$value,
				'off'
			)
		);

		self::forget_cached( $name );

		return 1 === $inserted;
	}

	/**
	 * Drop the option from the object cache, including the "this option does
	 * not exist" list get_option() filled before the insert.
	 *
	 * @param string $name Option name.
	 */
	private static function forget_cached( string $name ): void {
		if ( ! function_exists( 'wp_cache_delete' ) || ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_set' ) ) {
			return;
		}

		$missing = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $missing ) && isset( $missing[ $name ] ) ) {
			unset( $missing[ $name ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}

		wp_cache_delete( $name, 'options' );
	}
}
