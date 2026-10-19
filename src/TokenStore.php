<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stores the Notion integration token encrypted at rest.
 *
 * Threat model: defends against DB-only leaks (e.g. SQL injection in another
 * plugin, leaked DB backups, dumped staging clones). Does not defend against
 * full server compromise — the encryption key is derived from WP's AUTH_KEY,
 * which lives in wp-config.php on the filesystem.
 */
final class TokenStore
{
    private const PREFIX = 'enc:v1:';
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    /** The cipher is injectable only so a test can force an encryption failure. */
    public function __construct(private readonly string $cipher = self::CIPHER)
    {
    }

    /**
     * Returns the plaintext token (decrypts if stored encrypted, returns as-is
     * if legacy plaintext). Empty string if not set or decryption fails.
     */
    public function get(): string
    {
        $raw = $this->getRaw();
        if ($raw === '') {
            return '';
        }
        if (!str_starts_with($raw, self::PREFIX)) {
            return $raw;
        }
        return $this->decrypt(substr($raw, strlen(self::PREFIX)));
    }

    /**
     * Returns the stored option value as-is (encrypted or plaintext).
     * Used by the Settings sanitize_callback to preserve the existing value
     * when the user submits an empty token field.
     */
    public function getRaw(): string
    {
        return (string) get_option(Plugin::OPTION_TOKEN, '');
    }

    /**
     * Whether a token is stored, but as plaintext rather than ciphertext.
     *
     * True only when {@see encryptForStorage()} fell back — OpenSSL missing the
     * cipher, or the AUTH_KEY-derived key unusable. The fallback is deliberate
     * (a plugin that refuses to save a token is worse than one that saves it
     * readable) but it is invisible, and the settings screen asserts "encrypted
     * at rest" from the mere presence of a token. This lets it tell the truth.
     */
    public function isPlaintext(): bool
    {
        $raw = $this->getRaw();

        return $raw !== '' && !str_starts_with($raw, self::PREFIX);
    }

    public function isSet(): bool
    {
        return $this->getRaw() !== '';
    }

    /**
     * Whether a token is stored encrypted but no longer decrypts.
     *
     * The key comes from the site's wp-config.php keys ({@see keyConstants()}),
     * so a host move that writes new ones leaves the option full and the token
     * unusable: get() answers '' and every sync fails as "no token". Asked at
     * read time rather than set from core's `gather_grove/site/keys_changed`,
     * so it is also right when the keys come back, and on a site whose keys
     * changed before core could notice.
     */
    public function isUnreadable(): bool
    {
        $raw = $this->getRaw();

        return str_starts_with($raw, self::PREFIX) && $this->get() === '';
    }

    /**
     * The wp-config.php constants the key is derived from, for core's
     * "security keys changed" notice (`gather_grove/site/key_dependents`).
     *
     * AUTH_KEY alone when it is set to a real value; otherwise the key is
     * wp_salt('auth'), which is AUTH_KEY + AUTH_SALT (each from wp-config.php or,
     * when missing, from the database).
     *
     * @return list<string>
     */
    public static function keyConstants(): array
    {
        return self::authKeyMaterial() !== '' ? ['AUTH_KEY'] : ['AUTH_KEY', 'AUTH_SALT'];
    }

    public function set(string $plaintext): void
    {
        if ($plaintext === '') {
            $this->clear();
            return;
        }
        update_option(Plugin::OPTION_TOKEN, $this->encryptForStorage($plaintext), false);
    }

    public function clear(): void
    {
        delete_option(Plugin::OPTION_TOKEN);
    }

    /**
     * Migrates a legacy plaintext token to encrypted storage. Idempotent —
     * already-encrypted tokens and empty options are left alone.
     */
    public function migrateIfNeeded(): void
    {
        $raw = $this->getRaw();
        if ($raw === '' || str_starts_with($raw, self::PREFIX)) {
            return;
        }
        $this->set($raw);
    }

    /**
     * Returns the encrypted, prefixed string suitable for storage in the option.
     * Public so the Settings sanitize_callback can use it directly.
     */
    public function encryptForStorage(string $plaintext): string
    {
        $encrypted = $this->encrypt($plaintext);
        if ($encrypted === null) {
            // Stored unprefixed, get() reads it back as legacy plaintext — the
            // token stays usable. Under the prefix, decrypt() would return ''
            // and the UI would claim Notion is not connected.
            DebugLog::warning('Token encryption failed; storing plaintext as fallback.');
            return $plaintext;
        }
        return self::PREFIX . $encrypted;
    }

    private function encrypt(string $plaintext): ?string
    {
        $key = $this->key();
        $iv  = random_bytes(self::IV_LEN);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            $this->cipher,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LEN
        );
        if ($ciphertext === false) {
            return null;
        }
        return base64_encode($iv . $tag . $ciphertext);
    }

    private function decrypt(string $b64): string
    {
        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) < self::IV_LEN + self::TAG_LEN + 1) {
            return '';
        }
        $iv         = substr($bytes, 0, self::IV_LEN);
        $tag        = substr($bytes, self::IV_LEN, self::TAG_LEN);
        $ciphertext = substr($bytes, self::IV_LEN + self::TAG_LEN);
        $plain = openssl_decrypt(
            $ciphertext,
            $this->cipher,
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        return $plain === false ? '' : $plain;
    }

    /**
     * Derives a 32-byte AES-256 key from WP's AUTH_KEY. Falls back to wp_salt('auth')
     * if AUTH_KEY isn't defined or is the placeholder default.
     */
    private function key(): string
    {
        $material = self::authKeyMaterial();
        if ($material === '' && function_exists('wp_salt')) {
            $material = (string) wp_salt('auth');
        }
        if ($material === '') {
            $material = 'notion-form-sync-fallback';
        }
        return hash('sha256', $material, true);
    }

    /** AUTH_KEY when wp-config.php sets it to a real value, else ''. */
    private static function authKeyMaterial(): string
    {
        if (!defined('AUTH_KEY')) {
            return '';
        }
        $candidate = (string) constant('AUTH_KEY');

        return ($candidate !== '' && $candidate !== 'put your unique phrase here') ? $candidate : '';
    }
}
