<?php

/**
 * Bridges the plugin securely to your Central API Hub instead of Google directly.
 *
 * @package     WP_AI_Alt_Generator
 */

if (! defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

if (! class_exists('WP_AI_Alt_Gen_Gemini_Adapter')) {

  class WP_AI_Alt_Gen_Gemini_Adapter
  {

    /**
     * Dispatches image data and requested metadata targets to your central server gateway.
     *
     * @param string $image_url    URL of the image attachment to process.
     * @param string $site_context Relevant context or site details.
     * @return array|WP_Error      Structured array of generated metadata fields or WP_Error on failure.
     */
    public static function generate_alt_text($image_url, $site_context)
    {
      // Deliberate action (a Generate click, single or bulk) — this is the
      // trigger point for first contact with WilderWoods AltText Cloud now, rather than
      // silent activation. No-op after the first successful call.
      WP_AI_Alt_Gen_Sync_Key::ensure_account_registered();

      $settings  = get_option('wp_ai_alt_gen_settings', array());
      $sync_key  = WP_AI_Alt_Gen_Sync_Key::get_key();

      // Determine active metadata generation targets based on user settings
      $targets = array();
      if (! empty($settings['gen_alt_text'] ?? 1)) {
        $targets[] = 'alt_text';
      }
      if (! empty($settings['gen_title'] ?? 0)) {
        $targets[] = 'title';
      }
      if (! empty($settings['gen_caption'] ?? 0)) {
        $targets[] = 'caption';
      }
      if (! empty($settings['gen_description'] ?? 0)) {
        $targets[] = 'description';
      }

      // Fall back to alt_text if no fields are checked
      if (empty($targets)) {
        $targets[] = 'alt_text';
      }

      // Target Central Hub Gateway URL
      $central_hub_url = 'https://alt-text-api.vercel.app/api/alt-text';

      // Package payload — sync_key is the single account identifier sent,
      // matching the Vercel /api/alt-text.js contract.
      $body = array(
        'sync_key'     => $sync_key,
        'image_url'    => $image_url,
        'site_context' => $site_context,
        'targets'      => $targets,
        'domain'       => wp_parse_url(get_site_url(), PHP_URL_HOST),
      );

      // Dispatch request to central gateway
      $response = wp_remote_post($central_hub_url, array(
        'timeout'   => 45,
        'sslverify' => true,
        'headers'   => array('Content-Type' => 'application/json'),
        'body'      => wp_json_encode($body),
      ));

      if (is_wp_error($response)) {
        return $response;
      }

      $response_code = wp_remote_retrieve_response_code($response);
      $response_body = wp_remote_retrieve_body($response);

      if (200 !== $response_code) {
        $data = json_decode($response_body, true);

        if (is_array($data) && isset($data['remaining_credits'])) {
          update_option('altcraft_credit_balance', (int) $data['remaining_credits']);
          delete_transient('altcraft_credit_balance_cache');
        }

        if (is_array($data) && ! empty($data['error'])) {
          return new WP_Error('hub_failure', esc_html($data['error']));
        }
        if (is_array($data) && ! empty($data['message'])) {
          return new WP_Error('hub_failure', esc_html($data['message']));
        }

        $raw_summary = wp_strip_all_tags(trim($response_body));
        $error_msg   = ! empty($raw_summary) ? substr($raw_summary, 0, 120) : 'Response Empty Data';
        return new WP_Error('hub_failure', 'Hub HTTP ' . $response_code . ' - ' . $error_msg);
      }

      $data = json_decode($response_body, true);

      if (isset($data['success']) && true === $data['success']) {
        // Return structured data array with all returned metadata fields
        $result = array();

        if (isset($data['alt_text'])) {
          $result['alt_text'] = $data['alt_text'];
        }
        if (isset($data['title'])) {
          $result['title'] = $data['title'];
        }
        if (isset($data['caption'])) {
          $result['caption'] = $data['caption'];
        }
        if (isset($data['description'])) {
          $result['description'] = $data['description'];
        }

        // Fallback if returned object was wrapped in a nested 'data' array
        if (empty($result) && isset($data['data']) && is_array($data['data'])) {
          $result = $data['data'];
        }

        // Immediately refresh the locally cached credit balance so every UI
        // location showing it (settings page, bulk page, tablenav, grid view)
        // reflects reality right after this generation, instead of waiting
        // for the next periodic settings-page ping. Also surfaced in the
        // returned array (under a leading-underscore key so it's clearly not
        // a real metadata field) so callers can pass it back to the browser
        // for on-the-fly UI updates without a page reload.
        if (isset($data['remaining_credits'])) {
          update_option('altcraft_credit_balance', (int) $data['remaining_credits']);
          delete_transient('altcraft_credit_balance_cache');
          $result['_remaining_credits'] = (int) $data['remaining_credits'];
        }

        if (! empty($result)) {
          return $result;
        }
      }

      return new WP_Error('parsing_failure', __('Central hub returned an unexpected text response schema.', 'wilderwoods-alttext'));
    }
  }
}
