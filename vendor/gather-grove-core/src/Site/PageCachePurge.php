<?php
/**
 * Purge the full-page cache when Elementor deletes its generated CSS.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a page cache from serving pages that link CSS files Elementor has
 * just deleted.
 *
 * ## The bug this closes (The Paeony, 2026-12-16)
 *
 * `Elementor\Core\Files\Manager::clear_cache()` deletes every file in
 * `uploads/elementor/css/` on each `upgrader_process_complete` and on plugin
 * activation or deactivation. Gather Grove plugins update several times a
 * week. A full-page cache (Cloudways Varnish above all) keeps serving the old
 * HTML, which links the deleted `post-N.css` and `global-N-frontend-*.css`.
 * Elementor only writes those files again when PHP renders the page, so
 * visitors get an unstyled page (full-size logo, buttons in Elementor's
 * default blue) until the cache entry expires. The Paeony logged 448 such
 * CSS 404s in eleven days, in bursts after updates.
 *
 * ## What it does
 *
 * Elementor fires `elementor/core/files/clear_cache` right after it deletes
 * the files. On that hook, once per request:
 *
 * 1. Every full-page cache plugin it finds is told to clear itself: Breeze,
 *    WP Rocket, LiteSpeed Cache, SiteGround Optimizer, W3 Total Cache, WP
 *    Super Cache. Each through its own public function or action, and only
 *    when that function or action exists.
 * 2. On Cloudways ({@see is_cloudways()}), Varnish gets a regex PURGE of the
 *    whole host at `127.0.0.1:8080`. This runs even when Breeze is active:
 *    Breeze purges Varnish only when its own "auto purge" setting is on, and
 *    a second purge costs nothing.
 *
 * The next visit to each page is then rendered by PHP, and Elementor writes
 * the CSS back.
 *
 * ## Filters
 *
 * - {@see FILTER_ENABLED} (bool, default true): false turns the whole purge
 *   off.
 * - {@see FILTER_VARNISH_URL} (string): the PURGE URL. Default
 *   `http://127.0.0.1:8080/.*` on Cloudways, '' elsewhere. A site on another
 *   Varnish host can return its own URL; '' skips Varnish.
 *
 * {@see EVENT_PURGED} reports what was purged.
 *
 * Wired from the winning core copy only (bootstrap.php), so a site gets one
 * purge however many plugins vendor core.
 *
 * @since 0.96.0
 */
final class PageCachePurge {

	/** Elementor fires this after deleting `uploads/elementor/css/*`. */
	public const ELEMENTOR_HOOK = 'elementor/core/files/clear_cache';

	public const FILTER_ENABLED = 'gather_grove/site/page_cache_purge_enabled';

	public const FILTER_VARNISH_URL = 'gather_grove/site/varnish_purge_url';

	/**
	 * Fired after a purge with the list of caches it cleared, e.g.
	 * `[ 'breeze', 'varnish' ]`. A failed Varnish PURGE is listed as
	 * `varnish:failed`.
	 */
	public const EVENT_PURGED = 'gather_grove/site/page_cache_purged';

	/** Cloudways Varnish: listens on loopback, accepts a regex PURGE. */
	public const CLOUDWAYS_VARNISH_URL = 'http://127.0.0.1:8080/.*';

	/**
	 * Whether this request has already purged.
	 *
	 * @var bool
	 */
	private static bool $done = false;

	/**
	 * Hooks the purge onto Elementor's cache-clear event.
	 */
	public static function register_hooks(): void {
		add_action( self::ELEMENTOR_HOOK, array( self::class, 'purge' ), 20 );
	}

	/**
	 * Clears every full-page cache found, once per request.
	 *
	 * @return string[] What was purged (empty when nothing ran).
	 */
	public static function purge(): array {
		if ( self::$done ) {
			return array();
		}
		self::$done = true;

		if ( ! (bool) apply_filters( self::FILTER_ENABLED, true ) ) {
			return array();
		}

		$purged = self::purge_plugins();

		$url = (string) apply_filters(
			self::FILTER_VARNISH_URL,
			self::is_cloudways() ? self::CLOUDWAYS_VARNISH_URL : ''
		);
		if ( '' !== $url ) {
			$purged[] = self::purge_varnish( $url ) ? 'varnish' : 'varnish:failed';
		}

		if ( array() !== $purged ) {
			/**
			 * Fires after a page-cache purge triggered by Elementor's CSS clear.
			 *
			 * @param string[] $purged What was purged.
			 */
			do_action( self::EVENT_PURGED, $purged );
		}

		return $purged;
	}

	/**
	 * Tells each active page-cache plugin to clear itself.
	 *
	 * @return string[] The plugins that were told.
	 */
	private static function purge_plugins(): array {
		$purged = array();

		$calls = array(
			'breeze'         => static function (): bool {
				if ( ! has_action( 'breeze_clear_all_cache' ) ) {
					return false;
				}
				do_action( 'breeze_clear_all_cache' );
				if ( has_action( 'breeze_clear_varnish' ) ) {
					do_action( 'breeze_clear_varnish' );
				}
				return true;
			},
			'wp-rocket'      => static function (): bool {
				if ( ! function_exists( 'rocket_clean_domain' ) ) {
					return false;
				}
				rocket_clean_domain();
				return true;
			},
			'litespeed'      => static function (): bool {
				if ( ! has_action( 'litespeed_purge_all' ) ) {
					return false;
				}
				do_action( 'litespeed_purge_all', 'Gather Grove: Elementor CSS cleared' );
				return true;
			},
			'sg-optimizer'   => static function (): bool {
				if ( ! function_exists( 'sg_cachepress_purge_cache' ) ) {
					return false;
				}
				sg_cachepress_purge_cache();
				return true;
			},
			'w3tc'           => static function (): bool {
				if ( ! function_exists( 'w3tc_flush_all' ) ) {
					return false;
				}
				w3tc_flush_all();
				return true;
			},
			'wp-super-cache' => static function (): bool {
				if ( ! function_exists( 'wp_cache_clear_cache' ) ) {
					return false;
				}
				wp_cache_clear_cache();
				return true;
			},
		);

		foreach ( $calls as $name => $call ) {
			try {
				if ( $call() ) {
					$purged[] = $name;
				}
			} catch ( \Throwable $e ) {
				// A cache plugin's error must never break a plugin update.
				error_log( '[gather-grove] page cache purge (' . $name . ') failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		return $purged;
	}

	/**
	 * Sends a regex PURGE for this site's host to Varnish.
	 *
	 * @param string $url The PURGE URL.
	 * @return bool Whether Varnish answered 200.
	 */
	private static function purge_varnish( string $url ): bool {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		$response = wp_remote_request(
			$url,
			array(
				'method'  => 'PURGE',
				'timeout' => 5,
				'headers' => array(
					'Host'           => $host,
					'X-Purge-Method' => 'regex',
				),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return true;
		}

		error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			'[gather-grove] Varnish purge after Elementor CSS clear failed: '
			. ( is_wp_error( $response ) ? $response->get_error_message() : (string) $code )
		);
		return false;
	}

	/**
	 * Whether this site runs on Cloudways (and so behind its Varnish).
	 *
	 * Plugin auto-updates run from cron or WP-CLI with no Varnish request
	 * header to read, so the install path decides: Cloudways apps live in
	 * `/home/<server>.cloudwaysapps.com/<app>/public_html/`, reached also as
	 * `/home/master/applications/<app>/public_html/`. A web request through
	 * Varnish (an `X-Varnish` header) counts too.
	 */
	public static function is_cloudways(): bool {
		if ( ! empty( $_SERVER['HTTP_X_VARNISH'] ) ) {
			return true;
		}

		$path = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
		return 1 === preg_match( '#\.cloudwaysapps\.com/|/applications/[^/]+/public_html/#', $path );
	}

	/**
	 * Test seam: forget that this request already purged.
	 */
	public static function reset(): void {
		self::$done = false;
	}
}
