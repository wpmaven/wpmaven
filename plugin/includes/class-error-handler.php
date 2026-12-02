<?php
/**
 * The connection's secrets, encrypted at rest, and the connection failures
 * the plugin logs.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-log.php';

class WebMaven_WP_Error_Handler {

    /** What an administrator reads when PHP cannot encrypt the connection's keys. */
    const ENCRYPTION_MISSING = 'WPMaven needs PHP\'s OpenSSL extension to keep its connection keys safe. Ask your host to turn it on, then connect again.';

    /** The code that goes with ENCRYPTION_MISSING in a REST answer. */
    const ENCRYPTION_MISSING_CODE = 'wpmaven_openssl_missing';

    /**
     * Whether PHP can encrypt and decrypt the connection's keys: OpenSSL
     * loaded, with AES-256-GCM. WordPress does not require OpenSSL, so a
     * host may run without it.
     */
    public static function encryption_available(): bool {
        static $available = null;
        if ($available === null) {
            $available = function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
                && function_exists('openssl_get_cipher_methods')
                && in_array('aes-256-gcm', array_map('strtolower', (array) openssl_get_cipher_methods()), true);
        }
        return $available;
    }

    /**
     * A connection step that failed, in the log: the event and its error,
     * never the visitor's address, browser or account.
     */
    public static function log_security_event($event, $details = array()) {
        $error = is_array($details) && isset($details['error']) && is_scalar($details['error'])
            ? (string) $details['error'] : '';
        WebMaven_Log::write(sanitize_key((string) $event) . ($error !== '' ? ': ' . sanitize_text_field($error) : ''));
    }

    /**
     * SECURITY: Encrypt sensitive data using AES-256-GCM with random IV.
     * Format: base64(iv + tag + ciphertext)
     */
    public static function encrypt_data($data) {
        if (empty($data) || !self::encryption_available()) {
            return '';
        }

        $key = hash('sha256', wp_salt('AUTH_KEY'), true); // 32 bytes for AES-256
        $iv = random_bytes(12); // 12 bytes for GCM

        $ciphertext = openssl_encrypt(
            $data,
            'AES-256-GCM',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,      // Authentication tag (output)
            '',        // AAD (none)
            16         // Tag length
        );

        if ($ciphertext === false) {
            return '';
        }

        // Format: base64(iv + tag + ciphertext)
        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * SECURITY: Decrypt sensitive data using AES-256-GCM.
     * Also supports legacy AES-256-CBC format for backward compatibility.
     */
    public static function decrypt_data($encrypted_data) {
        if (empty($encrypted_data) || !self::encryption_available()) {
            return '';
        }

        $key = hash('sha256', wp_salt('AUTH_KEY'), true);
        $decoded = base64_decode($encrypted_data);

        if ($decoded === false) {
            return '';
        }

        // Try GCM format first (12 IV + 16 tag + ciphertext = minimum 28 bytes)
        if (strlen($decoded) >= 28) {
            $iv = substr($decoded, 0, 12);
            $tag = substr($decoded, 12, 16);
            $ciphertext = substr($decoded, 28);

            $plaintext = openssl_decrypt( // nosemgrep: php.lang.security.audit.openssl-decrypt-validate.openssl-decrypt-validate (false is handled just below, spelled !== false)
                $ciphertext,
                'AES-256-GCM',
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );

            if ($plaintext !== false) {
                return $plaintext;
            }
        }

        // Fallback to legacy CBC format for backward compatibility
        $legacy_key = wp_salt('AUTH_KEY');
        $legacy_iv = substr($legacy_key, 0, 16);
        $plaintext = openssl_decrypt( // nosemgrep: php.lang.security.audit.openssl-decrypt-validate.openssl-decrypt-validate (false is handled just below, spelled !== false)
            $decoded,
            'AES-256-CBC',
            $legacy_key,
            OPENSSL_RAW_DATA,
            $legacy_iv
        );

        if ($plaintext !== false) {
            return $plaintext;
        }

        // Try legacy format without OPENSSL_RAW_DATA flag
        $plaintext = openssl_decrypt( // nosemgrep: php.lang.security.audit.openssl-decrypt-validate.openssl-decrypt-validate (false is handled just below, spelled !== false)
            base64_decode($encrypted_data),
            'AES-256-CBC',
            $legacy_key,
            0,
            $legacy_iv
        );

        return $plaintext !== false ? $plaintext : '';
    }
}
