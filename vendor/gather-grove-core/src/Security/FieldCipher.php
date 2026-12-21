<?php
/**
 * Field-level encryption for a studio's private data, column by column.
 *
 * @package GatherGrove\Core\Security
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Security;

use InvalidArgumentException;
use RuntimeException;
use SodiumException;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts one value at a time (a private message, an AI chat turn, a client
 * note, a health answer on a form) so that a database dump does not hand over
 * what members told the studio.
 *
 * ## Not the credential vault
 *
 * {@see CredentialVault} holds secrets a studio can paste again (an API key).
 * Its keys come from `AUTH_KEY`, and a changed `AUTH_KEY` makes it forget them
 * on purpose. Member data cannot be pasted again, so this class has its OWN
 * durable key that nothing rotates by accident (docs/security-standard.md §2).
 *
 * ## The key
 *
 * - `GATHER_GROVE_DATA_KEY` in `wp-config.php`, when defined and valid, is the
 *   current key. Valid means base64 of exactly 32 bytes (used as is), or any
 *   other string of 32 characters or more (hashed to 32 bytes with HMAC-SHA256).
 * - Otherwise the current key is a random 32-byte key in the option
 *   {@see OPTION} (base64, not autoloaded), created on first use.
 * - 🔑 The database key stays readable after the constant takes over, so values
 *   written before the move still decrypt. {@see needs_reencrypt()} finds them.
 * - 🚨 Nothing in core deletes {@see OPTION}. A plugin's uninstall or reset must
 *   not delete it either: every encrypted row in every plugin depends on it.
 *
 * ## The envelope
 *
 * `gg1:<key id>:<base64url( nonce ‖ ciphertext )>`, XChaCha20-Poly1305 (IETF)
 * with a random 24-byte nonce per value. The key id is the first 8 hex of an
 * HMAC of the key, so it names the key without revealing it. The additional
 * data is `gg1:<key id>:<context>`: a value encrypted for
 * `forms.entry.answer` fails to decrypt as `pulse.client.note`, so a row
 * cannot be copied into another column and read there.
 *
 * ## Legacy plain text
 *
 * Rows are encrypted in batches after a plugin starts writing envelopes, so
 * {@see decrypt()} passes any value without the `gg1:` prefix through as is.
 * A value WITH the prefix that does not decrypt is null, never the envelope.
 *
 * ## Static, unlike the vault
 *
 * The vault is an instance because each owner has its own store and keys. Here
 * there is one key for the site and the context travels with each call, so
 * there is no state to hold: static methods, like the other site-wide
 * Security classes.
 *
 * @since core#263
 */
final class FieldCipher {

	/** The database key: base64 of 32 random bytes. Never autoloaded, never deleted. */
	public const OPTION = 'gather_grove_data_key';

	/** The wp-config.php constant that, when valid, is the current key. */
	public const CONSTANT = 'GATHER_GROVE_DATA_KEY';

	public const PREFIX = 'gg1:';

	/** The Site Health test id (`site_status_tests` → direct). */
	public const HEALTH_TEST = 'gather_grove_data_key';

	private const KEY_BYTES   = 32;
	private const NONCE_BYTES = 24;
	private const TAG_BYTES   = 16;

	/** The HMAC data for a key id; the key is the HMAC key, so the id reveals nothing. */
	private const KEY_ID_DATA = 'gather-grove-field-cipher-key-id';

	/** The HMAC key that turns a passphrase constant into 32 bytes. */
	private const PASSPHRASE_SALT = 'gather-grove-data-key';

	/**
	 * Register the Site Health test. Nothing else is hooked: the cipher runs
	 * only when a plugin calls it.
	 */
	public static function register_hooks(): void {
		add_filter( 'site_status_tests', array( self::class, 'add_site_health_test' ) );
	}

	// ── Public API ──────────────────────────────────────────────────────

	/**
	 * Whether {@see encrypt()} can run here. Does not create the key.
	 *
	 * False when the AEAD functions are missing (WordPress's sodium_compat
	 * normally supplies them) or when the stored key is damaged. A damaged key
	 * is never replaced: rows written under it would be lost for good.
	 */
	public static function is_available(): bool {
		if ( ! self::has_sodium() ) {
			return false;
		}

		if ( null !== self::constant_key() ) {
			return true;
		}

		// Absent is fine (it is created on first use); present but damaged is not.
		return ! self::db_option_exists() || null !== self::db_key();
	}

	/**
	 * Where the current key lives: 'constant' or 'database'.
	 */
	public static function key_source(): string {
		return null !== self::constant_key() ? 'constant' : 'database';
	}

	/**
	 * Encrypt one value for one column.
	 *
	 * @param string $plain   The text. An empty string stays empty.
	 * @param string $context Where the value lives, e.g. `forms.entry.answer`:
	 *                        lowercase letters, digits, `.`, `_`, `-`.
	 * @return string The `gg1:` envelope.
	 *
	 * @throws InvalidArgumentException When the context is not a valid name.
	 * @throws RuntimeException         When there is no usable key or cipher.
	 *                                  Check {@see is_available()} first.
	 */
	public static function encrypt( string $plain, string $context ): string {
		self::assert_context( $context );

		if ( '' === $plain ) {
			return '';
		}

		if ( ! self::has_sodium() ) {
			throw new RuntimeException( 'FieldCipher: the XChaCha20-Poly1305 functions are not available.' );
		}

		$key = self::current_key( true );

		if ( null === $key ) {
			throw new RuntimeException( 'FieldCipher: no usable data key.' );
		}

		$key_id = self::key_id( $key );
		$nonce  = random_bytes( self::NONCE_BYTES );

		try {
			$sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plain, self::aad( $key_id, $context ), $nonce, $key );
		} catch ( SodiumException $e ) {
			throw new RuntimeException( 'FieldCipher: encryption failed.' );
		}

		return self::PREFIX . $key_id . ':' . self::base64url_encode( $nonce . $sealed );
	}

	/**
	 * Decrypt one value read from a column.
	 *
	 * @param string $value   What the column holds.
	 * @param string $context The context it was encrypted for.
	 * @return string|null The text; the value itself when it is legacy plain
	 *                     text (no `gg1:` prefix); null when it is an envelope
	 *                     that cannot be opened (unknown key, tampered, wrong
	 *                     context, damaged).
	 *
	 * @throws InvalidArgumentException When the context is not a valid name.
	 */
	public static function decrypt( string $value, string $context ): ?string {
		self::assert_context( $context );

		if ( ! self::is_encrypted( $value ) ) {
			return $value;
		}

		$parsed = self::parse( $value );

		if ( null === $parsed || ! self::has_sodium() ) {
			return null;
		}

		[ $key_id, $nonce, $sealed ] = $parsed;

		$key = self::keyring()[ $key_id ] ?? null;

		if ( null === $key ) {
			return null;
		}

		try {
			$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $sealed, self::aad( $key_id, $context ), $nonce, $key );
		} catch ( SodiumException $e ) {
			return null;
		}

		return false === $plain ? null : $plain;
	}

	/**
	 * Whether a value is an envelope (starts with `gg1:`), readable or not.
	 */
	public static function is_encrypted( string $value ): bool {
		return 0 === strncmp( $value, self::PREFIX, strlen( self::PREFIX ) );
	}

	/**
	 * Whether a value is an envelope under a key that is not the current one,
	 * for a later batch that re-encrypts. Plain text answers false: it needs
	 * encrypting, which is a different batch.
	 */
	public static function needs_reencrypt( string $value ): bool {
		if ( ! self::is_encrypted( $value ) ) {
			return false;
		}

		$parsed  = self::parse( $value );
		$current = self::current_key( false );

		if ( null === $parsed || null === $current ) {
			return true;
		}

		return ! hash_equals( self::key_id( $current ), $parsed[0] );
	}

	/**
	 * Bring one stored value up to date: plain text is encrypted, an envelope
	 * under an older key is re-encrypted under the current one, a current
	 * envelope comes back unchanged. For the batches plugins run later; it
	 * never wraps an envelope inside another.
	 *
	 * @return string|null The value to store, or null when it is an envelope
	 *                     that cannot be opened (leave that row alone).
	 *
	 * @throws InvalidArgumentException When the context is not a valid name.
	 * @throws RuntimeException         When there is no usable key or cipher.
	 */
	public static function reencrypt( string $value, string $context ): ?string {
		if ( self::is_encrypted( $value ) && ! self::needs_reencrypt( $value ) ) {
			return null === self::decrypt( $value, $context ) ? null : $value;
		}

		$plain = self::decrypt( $value, $context );

		return null === $plain ? null : self::encrypt( $plain, $context );
	}

	// ── Site Health ─────────────────────────────────────────────────────

	/**
	 * `site_status_tests`: add the direct test.
	 *
	 * @param mixed $tests WordPress's tests.
	 * @return mixed
	 */
	public static function add_site_health_test( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$tests['direct'][ self::HEALTH_TEST ] = array(
			'label' => __( 'Gather Grove data key', 'gather-grove-core' ),
			'test'  => array( self::class, 'site_health_test' ),
		);

		return $tests;
	}

	/**
	 * Where the key lives. Read-only: it never creates the key.
	 *
	 * - In wp-config.php → good.
	 * - In the database → recommended, with the exact wp-config.php line to
	 *   copy, built from the database key so its key id does not change.
	 * - Not created yet → good (nothing has been encrypted).
	 * - The constant is set but unusable, or the stored key is damaged →
	 *   critical.
	 *
	 * @return array<string, mixed>
	 */
	public static function site_health_test(): array {
		$badge = array(
			'label' => __( 'Security', 'gather-grove-core' ),
			'color' => 'blue',
		);

		$result = array(
			'label'       => __( 'Gather Grove’s data key is in wp-config.php', 'gather-grove-core' ),
			'status'      => 'good',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'Gather Grove encrypts private member data (messages, notes, form answers) with this key. Keep a copy of wp-config.php with your backups: without the key, that data cannot be read.', 'gather-grove-core' ) . '</p>',
			'actions'     => '',
			'test'        => self::HEALTH_TEST,
		);

		if ( defined( self::CONSTANT ) && null === self::constant_key() ) {
			$result['label']          = __( 'Gather Grove’s data key in wp-config.php is not usable', 'gather-grove-core' );
			$result['status']         = 'critical';
			$result['badge']['color'] = 'red';
			$result['description']    = '<p>' . esc_html(
				sprintf(
					/* translators: %s: the PHP constant's name. */
					__( '%s is defined but is neither base64 of 32 bytes nor a phrase of at least 32 characters, so it is ignored and the key in the database is used instead. Correct the line in wp-config.php.', 'gather-grove-core' ),
					self::CONSTANT
				)
			) . '</p>';

			return $result;
		}

		if ( self::db_option_exists() && null === self::db_key() ) {
			$result['label']          = __( 'Gather Grove’s stored data key is damaged', 'gather-grove-core' );
			$result['status']         = 'critical';
			$result['badge']['color'] = 'red';
			$result['description']    = '<p>' . esc_html(
				sprintf(
					/* translators: %s: the option name. */
					__( 'The option %s does not hold a valid key, so private data cannot be encrypted or read. Restore it from a backup; do not delete it.', 'gather-grove-core' ),
					self::OPTION
				)
			) . '</p>';

			return $result;
		}

		if ( null !== self::constant_key() ) {
			if ( null !== self::db_key() ) {
				$result['description'] .= '<p>' . esc_html(
					sprintf(
						/* translators: %s: the option name. */
						__( 'The older key in the database option %s is still used to read data written before the move. Keep it.', 'gather-grove-core' ),
						self::OPTION
					)
				) . '</p>';
			}

			return $result;
		}

		$db_key = self::db_key();

		if ( null === $db_key ) {
			$result['label']       = __( 'Gather Grove has not created a data key yet', 'gather-grove-core' );
			$result['description'] = '<p>' . esc_html__( 'Nothing has been encrypted yet. A key is created the first time a Gather Grove plugin stores private data.', 'gather-grove-core' ) . '</p>';

			return $result;
		}

		$result['label']          = __( 'Move Gather Grove’s data key into wp-config.php', 'gather-grove-core' );
		$result['status']         = 'recommended';
		$result['badge']['color'] = 'orange';
		$result['description']    = '<p>' . esc_html__( 'Gather Grove’s data key is stored in the database, next to the data it protects. A copy of the database alone is then enough to read private member data. Copy this line into wp-config.php, above “That’s all, stop editing!”. The key stays the same, so everything already encrypted still reads. Keep the database copy too.', 'gather-grove-core' ) . '</p>'
			. '<p><code>' . esc_html( self::config_line( $db_key ) ) . '</code></p>';

		return $result;
	}

	/**
	 * The wp-config.php line that makes a key the constant.
	 */
	private static function config_line( string $key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary key shown for wp-config.php, not code obfuscation.
		return "define( '" . self::CONSTANT . "', '" . base64_encode( $key ) . "' );";
	}

	// ── Keys ────────────────────────────────────────────────────────────

	/**
	 * Every key that can decrypt, by key id: the constant's and the database's.
	 *
	 * @return array<string, string>
	 */
	private static function keyring(): array {
		$ring = array();

		foreach ( array( self::constant_key(), self::db_key() ) as $key ) {
			if ( null !== $key ) {
				$ring[ self::key_id( $key ) ] = $key;
			}
		}

		return $ring;
	}

	/**
	 * The key new values are written under.
	 *
	 * @param bool $create Create the database key when there is none.
	 */
	private static function current_key( bool $create ): ?string {
		$constant = self::constant_key();

		if ( null !== $constant ) {
			return $constant;
		}

		if ( self::db_option_exists() ) {
			return self::db_key();
		}

		return $create ? self::create_db_key() : null;
	}

	/**
	 * The constant's key, or null when it is not defined or not usable.
	 */
	private static function constant_key(): ?string {
		if ( ! defined( self::CONSTANT ) ) {
			return null;
		}

		$raw = constant( self::CONSTANT );

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$raw = trim( $raw );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary key from wp-config.php, not code obfuscation.
		$decoded = base64_decode( $raw, true );

		if ( false !== $decoded && self::KEY_BYTES === strlen( $decoded ) ) {
			return $decoded;
		}

		if ( strlen( $raw ) >= self::KEY_BYTES ) {
			return hash_hmac( 'sha256', $raw, self::PASSPHRASE_SALT, true );
		}

		return null;
	}

	private static function db_option_exists(): bool {
		return false !== get_option( self::OPTION, false );
	}

	/**
	 * The database key, or null when absent or damaged.
	 */
	private static function db_key(): ?string {
		return self::decode_key( get_option( self::OPTION, '' ) );
	}

	/**
	 * @param mixed $stored An option value.
	 */
	private static function decode_key( $stored ): ?string {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary key stored in an option, not code obfuscation.
		$decoded = base64_decode( $stored, true );

		return false !== $decoded && self::KEY_BYTES === strlen( $decoded ) ? $decoded : null;
	}

	/**
	 * Create the database key, once, even when two requests try at the same time.
	 *
	 * 🚨 Not `add_option()`: WordPress writes it as `INSERT … ON DUPLICATE KEY
	 * UPDATE`, so the second of two racing requests OVERWRITES the first
	 * request's key, and whatever the first encrypted in between is lost.
	 * `INSERT IGNORE` keeps the first row; then both requests read back the
	 * row that won, from the database itself (not the object cache).
	 *
	 * @return string|null The key that won, or null when none could be stored.
	 */
	private static function create_db_key(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary key stored in an option, not code obfuscation.
		$candidate = base64_encode( random_bytes( self::KEY_BYTES ) );

		if ( is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- first-writer-wins insert; add_option() overwrites on a race (see above).
			$wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
					$wpdb->options,
					self::OPTION,
					$candidate,
					'off'
				)
			);

			self::forget_cached_option();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read the winning row past any cache.
			$stored = $wpdb->get_var(
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::OPTION )
			);

			return self::decode_key( $stored );
		}

		// No database handle (unit tests, odd bootstraps): the options API.
		add_option( self::OPTION, $candidate, '', false );

		return self::db_key();
	}

	/**
	 * Drop the option from the object cache, including the "this option does
	 * not exist" list get_option() filled before the insert.
	 */
	private static function forget_cached_option(): void {
		if ( ! function_exists( 'wp_cache_delete' ) || ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_set' ) ) {
			return;
		}

		$missing = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $missing ) && isset( $missing[ self::OPTION ] ) ) {
			unset( $missing[ self::OPTION ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}

		wp_cache_delete( self::OPTION, 'options' );
	}

	/**
	 * A short, stable name for a key that reveals nothing about it.
	 */
	private static function key_id( string $key ): string {
		return substr( hash_hmac( 'sha256', self::KEY_ID_DATA, $key ), 0, 8 );
	}

	// ── Envelope ────────────────────────────────────────────────────────

	/**
	 * @return array{0: string, 1: string, 2: string}|null Key id, nonce, ciphertext.
	 */
	private static function parse( string $value ): ?array {
		if ( 1 !== preg_match( '/^gg1:([0-9a-f]{8}):([A-Za-z0-9_-]+)$/', $value, $m ) ) {
			return null;
		}

		$bytes = self::base64url_decode( $m[2] );

		if ( null === $bytes || strlen( $bytes ) <= self::NONCE_BYTES + self::TAG_BYTES ) {
			return null;
		}

		return array( $m[1], substr( $bytes, 0, self::NONCE_BYTES ), substr( $bytes, self::NONCE_BYTES ) );
	}

	private static function aad( string $key_id, string $context ): string {
		return self::PREFIX . $key_id . ':' . $context;
	}

	/**
	 * @throws InvalidArgumentException When the context is not a valid name.
	 */
	private static function assert_context( string $context ): void {
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9._-]{0,99}$/', $context ) ) {
			throw new InvalidArgumentException( 'FieldCipher context must be a lowercase name such as "forms.entry.answer".' );
		}
	}

	private static function has_sodium(): bool {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
	}

	private static function base64url_encode( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext stored in a column, not code obfuscation.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	private static function base64url_decode( string $text ): ?string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext stored in a column, not code obfuscation.
		$bytes = base64_decode( strtr( $text, '-_', '+/' ), true );

		return false === $bytes ? null : $bytes;
	}
}
