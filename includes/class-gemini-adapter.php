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

    public static function generate_alt_text($image_id, $image_url, $site_context)
    {
      WP_AI_Alt_Gen_Sync_Key::ensure_account_registered();

      $settings  = get_option('wp_ai_alt_gen_settings', array());
      $sync_key  = WP_AI_Alt_Gen_Sync_Key::get_key();

      $targets = array();
      if (! empty($settings['gen_alt_text'] ?? 1)) $targets[] = 'alt_text';
      if (! empty($settings['gen_title'] ?? 0)) $targets[] = 'title';
      if (! empty($settings['gen_caption'] ?? 0)) $targets[] = 'caption';
      if (! empty($settings['gen_description'] ?? 0)) $targets[] = 'description';
      if (empty($targets)) $targets[] = 'alt_text';

      // Determine target language for the AI prompt
      $saved_language = $settings['language'] ?? 'site';
      $target_language = 'English'; // Safe fallback

      if ($saved_language === 'site' || empty($saved_language)) {
          $locale = get_locale();
          $locale_map = array(
            'en_US' => 'English', 'en_GB' => 'English', 'en_AU' => 'English', 'en_CA' => 'English', 'en_ZA' => 'English',
            'nl_NL' => 'Dutch', 'nl_BE' => 'Dutch',
            'fr_FR' => 'French', 'fr_BE' => 'French', 'fr_CA' => 'French',
            'de_DE' => 'German', 'de_AT' => 'German', 'de_CH' => 'German',
            'it_IT' => 'Italian',
            'pt_PT' => 'Portuguese', 'pt_BR' => 'Portuguese',
            'es_ES' => 'Spanish', 'es_MX' => 'Spanish', 'es_AR' => 'Spanish',
            'zh_CN' => 'Chinese', 'zh_TW' => 'Chinese',
            'ja' => 'Japanese',
            'ko_KR' => 'Korean',
            'ar' => 'Arabic', 'ar_SA' => 'Arabic',
            'af' => 'Afrikaans',
          );
          $target_language = $locale_map[$locale] ?? 'English';
      } else {
          $target_language = $saved_language;
      }

      // Attempt 1: URL only — minimal bandwidth for everyone.
      $body = array(
        'sync_key'        => $sync_key,
        'image_url'       => $image_url,
        'site_context'    => $site_context,
        'targets'         => $targets,
        'domain'          => wp_parse_url(get_site_url(), PHP_URL_HOST),
        'target_language' => $target_language,
      );

      $response = self::dispatch_to_hub($body);
      if (is_wp_error($response)) {
        return $response;
      }

      $response_code = wp_remote_retrieve_response_code($response);
      $response_body = wp_remote_retrieve_body($response);
      $data          = json_decode($response_body, true);

      // Attempt 2: ONLY if the hub told us its own fetch was blocked.
      if (422 === $response_code && is_array($data) && ! empty($data['needs_base64'])) {
        $local_file_path = self::resolve_local_file_path($image_id);

        if ($local_file_path) {
          $file_size = @filesize($local_file_path);
          // 3MB guard: base64 inflates ~33%, Vercel's body limit is 4.5MB.
          if (false !== $file_size && $file_size > 0 && $file_size <= 3 * 1024 * 1024) {
            $image_data = @file_get_contents($local_file_path);
            if (false !== $image_data && '' !== $image_data) {
              $body['image_base64'] = base64_encode($image_data);
              $body['mime_type']    = get_post_mime_type($image_id);

              $response      = self::dispatch_to_hub($body);
              if (is_wp_error($response)) {
                return $response;
              }
              $response_code = wp_remote_retrieve_response_code($response);
              $response_body = wp_remote_retrieve_body($response);
              $data          = json_decode($response_body, true);
            }
          }
        }
      }

      if (200 !== $response_code) {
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

      if (isset($data['success']) && true === $data['success']) {
        $result = array();

        if (isset($data['data']) && is_array($data['data'])) {
          $result = $data['data'];
        } else {
          if (isset($data['alt_text'])) $result['alt_text'] = $data['alt_text'];
          if (isset($data['title'])) $result['title'] = $data['title'];
          if (isset($data['caption'])) $result['caption'] = $data['caption'];
          if (isset($data['description'])) $result['description'] = $data['description'];
        }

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

    /**
     * Sends the payload to the central hub gateway.
     */
    private static function dispatch_to_hub($body)
    {
      return wp_remote_post('https://alt-text-api.vercel.app/api/alt-text', array(
        'timeout'   => 45,
        'sslverify' => true,
        'headers'   => array('Content-Type' => 'application/json'),
        'body'      => wp_json_encode($body),
      ));
    }

    private static function resolve_local_file_path($image_id)
    {
      $attachment_file = get_attached_file($image_id);
      $meta = wp_get_attachment_metadata($image_id);
      $upload_dir = wp_get_upload_dir();

      if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
        $base_dir = dirname($attachment_file);
        $relative_dir = !empty($meta['file']) ? dirname($meta['file']) : '';

        foreach (array('large', 'medium_large', 'medium') as $preferred_size) {
          if (!empty($meta['sizes'][$preferred_size]['file'])) {
            $filename = $meta['sizes'][$preferred_size]['file'];

            $candidate1 = $base_dir . '/' . $filename;
            if (file_exists($candidate1)) {
              return $candidate1;
            }

            if ($relative_dir && $relative_dir !== '.') {
              $candidate2 = $upload_dir['basedir'] . '/' . $relative_dir . '/' . $filename;
              if (file_exists($candidate2)) {
                return $candidate2;
              }
            }
          }
        }
      }

      if ($attachment_file && file_exists($attachment_file)) {
        return $attachment_file;
      }

      if (!empty($meta['file'])) {
        $orig_candidate = $upload_dir['basedir'] . '/' . $meta['file'];
        if (file_exists($orig_candidate)) {
          return $orig_candidate;
        }
      }

      return false;
    }
  }
}
