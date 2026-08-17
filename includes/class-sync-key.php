<?php

/**
 * Manages the plugin's own opaque Account Sync Key.
 *
 * This key is generated locally the moment the plugin activates and is
 * completely independent of Freemius. It is the single identifier used to
 * create/look up the credit balance in the Neon database via the Vercel API,
 * and it's the value the user copy-pastes into a second site to share the
 * same credit pool.
 *
 * Freemius is only ever used to process a payment. A purchase is correlated
 * back to a sync key via the checkout return flow (see class-admin-settings.php),
 * never by using a Freemius identifier (license key, user ID, install ID) as
 * the credential itself — those are guessable/visible in places that aren't
 * secret, and this key is designed to behave like a bearer token instead.
 *
 * @package WP_AI_Alt_Generator
 */

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists('WP_AI_Alt_Gen_Sync_Key')) {

    class WP_AI_Alt_Gen_Sync_Key
    {
        const OPTION_NAME = 'altcraft_sync_key';

        /**
         * Returns the site's current sync key, generating and persisting one
         * on first call if it doesn't exist yet. Safe to call repeatedly —
         * this is the ONLY function anywhere in the plugin that should be
         * used to resolve "which account is this site."
         *
         * @return string
         */
        public static function get_key()
        {
            $existing = get_option(self::OPTION_NAME, '');

            if (! empty($existing) && is_string($existing)) {
                return $existing;
            }

            $new_key = self::generate_key();
            update_option(self::OPTION_NAME, $new_key, true);

            return $new_key;
        }

        /**
         * Overwrite the local sync key with one pasted in from another site,
         * so the credit pool from that account becomes shared with this site.
         * Called from the settings page save handler.
         *
         * @param string $key Raw user input.
         * @return string     The sanitized key that was actually saved (empty if invalid).
         */
        public static function set_key($key)
        {
            $clean = self::sanitize_key($key);

            if (! empty($clean)) {
                update_option(self::OPTION_NAME, $clean, true);

                // Any cached balance/status belongs to the OLD key — drop it
                // so the next page load re-fetches fresh data for the new key.
                delete_transient('altcraft_credit_balance_cache');
                delete_option('altcraft_credit_balance');
                delete_option('altcraft_license_status');
            }

            return $clean;
        }

        /**
         * Registers this site's sync key with WilderWoods AltText Cloud (granting the
         * free trial credits on first success) — but only once, and only
         * when called. Safe and cheap to call on every request: after the
         * first successful registration it's a single get_option() check
         * and returns immediately.
         *
         * Deliberately NOT called from the activation hook — WP.org's
         * Guideline 7 asks for explicit consent before a plugin contacts an
         * external server, and activation can fire in contexts the site
         * owner never consciously triggered (staging clones, multisite
         * network-activation, some hosts' auto-activate features). Calling
         * this from the first actual generation attempt and from the
         * settings page load instead ties it to something the person on
         * this site actually, deliberately did.
         *
         * If the request fails (network blip, API down), the "initialized"
         * flag is deliberately left unset so the next call retries — this
         * is NOT a fire-once-and-forget, it's fire-until-it-succeeds.
         *
         * @return void
         */
        public static function ensure_account_registered()
        {
            if (get_option('altcraft_account_initialized')) {
                return;
            }

            $sync_key = self::get_key();

            $response = wp_remote_post('https://alt-text-api.vercel.app/api/account/init', array(
                'timeout'   => 8,
                'sslverify' => true,
                'headers'   => array('Content-Type' => 'application/json'),
                'body'      => wp_json_encode(array(
                    'sync_key' => $sync_key,
                    'domain'   => wp_parse_url(get_site_url(), PHP_URL_HOST),
                )),
            ));

            if (is_wp_error($response)) {
                return;
            }

            $data = json_decode(wp_remote_retrieve_body($response), true);

            if (empty($data['success'])) {
                return;
            }

            if (! empty($data['sync_key']) && $data['sync_key'] !== $sync_key) {
                // Backend recognized this domain and handed back its
                // original account's sync_key — adopt it (see set_key()'s
                // own docs for why this matters on reinstall).
                self::set_key($data['sync_key']);
            }

            if (isset($data['remaining_credits'])) {
                update_option('altcraft_credit_balance', (int) $data['remaining_credits']);
            }

            update_option('altcraft_account_initialized', 1);
        }

        /**
         * Strict allow-list sanitizer: alphanumeric, underscore, hyphen only.
         * No whitespace, no quotes — safe to use directly in API payloads.
         */
        public static function sanitize_key($key)
        {
            return preg_replace('/[^A-Za-z0-9_\-]/', '', trim((string) $key));
        }

        /**
         * Generates a cryptographically-random 48-character hex token.
         *
         * @return string
         */
        private static function generate_key()
        {
            try {
                return bin2hex(random_bytes(24));
            } catch (Exception $e) {
                // Extremely unlikely fallback if random_bytes is unavailable.
                return wp_generate_password(48, false, false);
            }
        }
    }
}
