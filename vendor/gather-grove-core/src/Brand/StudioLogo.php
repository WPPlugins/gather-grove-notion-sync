<?php
/**
 * The studio's logo, for anything that needs to draw it.
 *
 * @package GatherGrove\Core\Brand
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Brand;

use GatherGrove\Core\Email\SafeImage;

defined( 'ABSPATH' ) || exit;

/**
 * One reader for the studio logo, because there was nearly none.
 *
 * 🚨 **The logo was reachable by exactly one plugin, and it was not the one
 * sending the newsletters.** Booking resolved it inside its own
 * `EmailSettings::get_styles()`, so `Core\Email\Layout` got a logo in a booking
 * confirmation and nothing in a Pulse broadcast — every Pulse email fell
 * through to the studio-name text branch, and a studio building a header block
 * with "show the logo" ticked got an empty coloured band.
 *
 * ⚠ **It was worse than a missing value: the key was being DROPPED.**
 * `Email\Styles::resolve()` emits only the keys named in its `DEFAULTS`, so
 * even a caller that passed `studio_logo_url` through would have watched it
 * vanish. Booking never noticed because it assembles its own defaults array
 * before calling core. That is why `studio_logo_url` is now in `DEFAULTS`
 * alongside this class — a value with no key is not readable by anyone.
 *
 * 🔑 The option is `gather_grove_branding`, and the prefix is the SUITE's
 * rather than Booking's — which is what makes this core's to read rather than
 * a cross-plugin dependency. Booking still writes it; nothing about the
 * settings screen changes.
 *
 * @since 0.50.0
 */
final class StudioLogo {

	private const OPTION = 'gather_grove_branding';

	/**
	 * The configured logo, as a URL an email can draw, or '' when unset.
	 *
	 * 🔑 Resolved at `medium_large` (768px). The header draws it up to 300px
	 * wide, and phones and Retina screens use two or three pixels for each of
	 * those, so `medium` (300px) arrived blurry.
	 *
	 * ⚠ Only when the file can be measured here. The drawn size comes from
	 * that measurement, and Outlook ignores the CSS cap, so a logo kept on
	 * another server would be drawn 768px wide there. Those keep `medium`.
	 *
	 * ⚠ Then through `SafeImage`, because both are INTERMEDIATE sizes, and on
	 * a site with an image optimiser every intermediate is a WebP that classic
	 * Outlook cannot decode. That is the same trap Booking fell into; reading the logo
	 * in one place is what stops it being fallen into twice.
	 */
	public static function url(): string {
		$id = self::id();

		if ( $id <= 0 || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return '';
		}

		$large = (string) wp_get_attachment_image_url( $id, 'medium_large' );

		if ( '' !== $large ) {
			$logo = SafeImage::logo( $large );

			if ( $logo['width'] > 0 ) {
				return $logo['url'];
			}
		}

		$url = (string) wp_get_attachment_image_url( $id, 'medium' );

		return '' !== $url ? SafeImage::url( $url ) : '';
	}

	public static function id(): int {
		$branding = get_option( self::OPTION, array() );

		if ( ! is_array( $branding ) ) {
			return 0;
		}

		return (int) ( $branding['studio_logo_id'] ?? 0 );
	}
}
