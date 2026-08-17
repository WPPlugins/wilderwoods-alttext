<?php

/**
 * Action Scheduler Background Queue & Retry Engine.
 *
 * @package WP_AI_Alt_Generator
 */

if (! defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

if (! class_exists('WP_AI_Alt_Gen_Bulk_Worker')) {
  class WP_AI_Alt_Gen_Bulk_Worker
  {
    const ACTION_HOOK = 'wp_ai_alt_gen_process_async_image';

    public function __construct()
    {
      add_action('wp_ajax_wp_ai_alt_gen_start_background_job', array($this, 'ajax_start_background_job'));
      add_action('wp_ajax_wp_ai_alt_gen_get_realtime_status', array($this, 'ajax_get_realtime_status'));
      add_action('wp_ajax_wp_ai_alt_gen_cancel_bulk_queue', array($this, 'ajax_cancel_bulk_queue'));
      add_action('wp_ajax_wp_ai_alt_gen_retry_failed_images', array($this, 'ajax_retry_failed_images'));
      add_action(self::ACTION_HOOK, array($this, 'execute_background_batch_worker'), 10, 1);
    }

    public static function has_active_metadata_targets()
    {
      $settings  = get_option('wp_ai_alt_gen_settings', array());
      $gen_alt   = ! isset($settings['gen_alt_text']) || ! empty($settings['gen_alt_text']);
      $gen_title = ! empty($settings['gen_title']);
      $gen_cap   = ! empty($settings['gen_caption']);
      $gen_desc  = ! empty($settings['gen_description']);
      return ($gen_alt || $gen_title || $gen_cap || $gen_desc);
    }

    public function ajax_start_background_job()
    {
      check_ajax_referer('wp_ai_alt_gen_bulk_nonce', 'nonce');

      if (! current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('Unauthorized access.', 'wilderwoods-alttext')));
      }

      if (! self::has_active_metadata_targets()) {
        wp_send_json_error(array('message' => __('No metadata targets selected in settings.', 'wilderwoods-alttext')));
      }

      if (get_transient('wp_ai_alt_gen_bulk_running')) {
        wp_send_json_error(array('message' => __('An active optimization task is already processing.', 'wilderwoods-alttext')));
      }

      $settings    = get_option('wp_ai_alt_gen_settings', array('overwrite' => 'no'));
      $overwrite   = isset($settings['overwrite']) ? $settings['overwrite'] : 'no';
      $image_ids   = WP_AI_Alt_Gen_Bulk_Processor::get_images_to_process($overwrite);
      $total_count = count($image_ids);

      if ($total_count === 0) {
        wp_send_json_error(array('message' => __('No images matched your filtering criteria.', 'wilderwoods-alttext')));
      }

      $structured_queue = array();
      foreach ($image_ids as $id) {
        $structured_queue[] = array('id' => absint($id), 'retry_count' => 0);
      }

      $status_data = array(
        'total'             => $total_count,
        'processed_success' => 0,
        'processed_failed'  => 0,
        'percent'           => 0,
        'queue'             => $structured_queue,
        'permanent_fails'   => array(),
        'cancelled'         => false,
        'log'               => array('[' . wp_date('H:i:s') . '] ' . __('Scheduled background server workers.', 'wilderwoods-alttext'))
      );

      set_transient('wp_ai_alt_gen_bulk_running', $status_data, 24 * HOUR_IN_SECONDS);

      if (function_exists('as_schedule_single_action')) {
        as_schedule_single_action(time() + 1, self::ACTION_HOOK, array(), 'wp-ai-alt-group');
        if (class_exists('ActionScheduler_QueueRunner')) {
          ActionScheduler_QueueRunner::instance()->run('wp-ai-alt-group');
        }
      } else {
        wp_schedule_single_event(time() + 1, self::ACTION_HOOK);
      }

      wp_send_json_success();
    }

    public function execute_background_batch_worker($attachment_id = null)
    {
      if (! self::has_active_metadata_targets()) {
        $this->complete_and_clean_transients();
        return;
      }

      if (! empty($attachment_id)) {
        $this->process_single_image_direct(absint($attachment_id));
        return;
      }

      $status = get_transient('wp_ai_alt_gen_bulk_running');
      if (! is_array($status) || empty($status['queue']) || ! empty($status['cancelled'])) {
        $this->complete_and_clean_transients();
        return;
      }

      $current_job = array_shift($status['queue']);
      $image_id    = absint($current_job['id']);
      $retries     = absint($current_job['retry_count']);
      $timestamp   = '[' . wp_date('H:i:s') . '] ';

      if (! wp_attachment_is_image($image_id)) {
        /* translators: %d: attachment ID */
        $status['log'][] = $timestamp . '❌ ' . sprintf(__('Attachment ID %d is not a valid image.', 'wilderwoods-alttext'), $image_id);
        $status['processed_failed']++;
        $this->save_and_continue_queue($status, 0);
        return;
      }

      $image_url = $this->resolve_image_url($image_id);
      $filename  = basename($image_url);

      $settings  = get_option('wp_ai_alt_gen_settings', array());
      $gen_alt   = ! isset($settings['gen_alt_text']) || ! empty($settings['gen_alt_text']);
      $gen_title = ! empty($settings['gen_title']);
      $gen_cap   = ! empty($settings['gen_caption']);
      $gen_desc  = ! empty($settings['gen_description']);

      $site_context = class_exists('WP_AI_Alt_Gen_Context_Builder') ? WP_AI_Alt_Gen_Context_Builder::get_site_context() : '';

      $response = null;
      if (class_exists('WP_AI_Alt_Gen_Gemini_Adapter')) {
        $response = WP_AI_Alt_Gen_Gemini_Adapter::generate_alt_text($image_id, $image_url, $site_context);
      } else {
        $status['log'][] = $timestamp . '❌ ' . __('Gemini Adapter class missing.', 'wilderwoods-alttext');
        $status['permanent_fails'][] = $image_id;
        $status['processed_failed']++;
        $this->save_and_continue_queue($status, 0);
        return;
      }

      if (! is_wp_error($response) && ! empty($response)) {
        $this->apply_generated_metadata($image_id, $response, $gen_alt, $gen_title, $gen_cap, $gen_desc);
        /* translators: %s: image filename */
        $status['log'][] = $timestamp . '✅ ' . sprintf(__('Generated metadata for: %s', 'wilderwoods-alttext'), $filename);
        $status['processed_success']++;
        $this->save_and_continue_queue($status, 7);
        return;
      }

      $error_code = is_wp_error($response) ? $response->get_error_code() : 'empty_response';
      $error_msg  = is_wp_error($response) ? $response->get_error_message() : __('Empty or invalid response from AI service.', 'wilderwoods-alttext');

      $http_code = 200;
      if (is_string($error_msg) && preg_match('/HTTP\s+(\d+)/i', $error_msg, $matches)) {
        $http_code = intval($matches[1]);
      }

      $is_permanent_error = (
        'invalid_license' === $error_code ||
        'no_credits' === $error_code ||
        'invalid_api_key' === $error_code ||
        401 === $http_code ||
        402 === $http_code ||
        403 === $http_code ||
        400 === $http_code ||
        (is_string($error_msg) && (stripos($error_msg, 'credit') !== false || stripos($error_msg, 'balance') !== false))
      );

      if ($is_permanent_error) {
        if (is_string($error_msg) && (stripos($error_msg, 'credit') !== false || stripos($error_msg, 'balance') !== false) || 402 === $http_code || 'no_credits' === $error_code) {
          $status['log'][] = $timestamp . '🛑 ' . __('No credits remaining. Halting queue. Please purchase more credits in Settings.', 'wilderwoods-alttext');
          $status['cancelled'] = true;
          $status['halted_no_credits'] = true;
          $status['permanent_fails'][] = $image_id;
          $status['processed_failed']++;
        } else {
          /* translators: 1: filename, 2: error code, 3: error message */
          $status['log'][] = $timestamp . '❌ ' . sprintf(__('Failed on %1$s: [%2$s] %3$s', 'wilderwoods-alttext'), $filename, $error_code, $error_msg);
          $status['permanent_fails'][] = $image_id;
          $status['processed_failed']++;
        }
        $this->save_and_continue_queue($status, 7);
        return;
      }

      $delay_cooldown = 7;
      if (429 === $http_code) {
        $delay_cooldown = 120;
        if (is_string($error_msg) && preg_match('/retry\s+after\s+(\d+)/i', $error_msg, $match_time)) {
          $delay_cooldown = max(7, intval($match_time[1]));
        }
      }

      $retries++;
      if ($retries <= 3) {
        /* translators: 1: filename, 2: attempt number */
        $status['log'][] = $timestamp . '🔄 ' . sprintf(__('AI service temporarily busy. Retrying %1$s (Attempt %2$d/3)...', 'wilderwoods-alttext'), $filename, $retries);
        $status['queue'][] = array('id' => $image_id, 'retry_count' => $retries);
        $this->save_and_continue_queue($status, (empty($status['queue']) ? $delay_cooldown : 7));
      } else {
        /* translators: 1: filename, 2: error message */
        $status['log'][] = $timestamp . '❌ ' . sprintf(__('Failed %1$s after 3 attempts. Error: %2$s', 'wilderwoods-alttext'), $filename, $error_msg);
        $status['permanent_fails'][] = $image_id;
        $status['processed_failed']++;
        $this->save_and_continue_queue($status, 7);
      }
    }

    private function process_single_image_direct($image_id)
    {
      if (! self::has_active_metadata_targets() || ! wp_attachment_is_image($image_id)) return;
      $image_url = $this->resolve_image_url($image_id);
      if (! $image_url) return;

      $settings  = get_option('wp_ai_alt_gen_settings', array());
      $gen_alt   = ! isset($settings['gen_alt_text']) || ! empty($settings['gen_alt_text']);
      $gen_title = ! empty($settings['gen_title']);
      $gen_cap   = ! empty($settings['gen_caption']);
      $gen_desc  = ! empty($settings['gen_description']);
      $site_context = class_exists('WP_AI_Alt_Gen_Context_Builder') ? WP_AI_Alt_Gen_Context_Builder::get_site_context() : '';

      if (! class_exists('WP_AI_Alt_Gen_Gemini_Adapter')) return;
      $response = WP_AI_Alt_Gen_Gemini_Adapter::generate_alt_text($image_id, $image_url, $site_context);

      if (! is_wp_error($response) && ! empty($response)) {
        $this->apply_generated_metadata($image_id, $response, $gen_alt, $gen_title, $gen_cap, $gen_desc);
      }
    }

    private function resolve_image_url($image_id)
    {
      $image_url = wp_get_attachment_image_url($image_id, 'large');
      if (! $image_url) $image_url = wp_get_attachment_image_url($image_id, 'medium_large');
      if (! $image_url) $image_url = wp_get_attachment_url($image_id);
      return $image_url;
    }

    private function apply_generated_metadata($image_id, $response, $gen_alt, $gen_title, $gen_cap, $gen_desc)
    {
      $settings  = get_option('wp_ai_alt_gen_settings', array('overwrite' => 'no'));
      $overwrite = isset($settings['overwrite']) && 'yes' === $settings['overwrite'];

      $attachment           = get_post($image_id);
      $existing_alt         = get_post_meta($image_id, '_wp_attachment_image_alt', true);
      $existing_title       = $attachment ? $attachment->post_title : '';
      $existing_caption     = $attachment ? $attachment->post_excerpt : '';
      $existing_description = $attachment ? $attachment->post_content : '';

      $has_text = function ($val) {
        return ! empty(trim((string) $val));
      };

      if (is_array($response)) {
        if ($gen_alt && ! empty($response['alt_text']) && ($overwrite || ! $has_text($existing_alt))) {
          update_post_meta($image_id, '_wp_attachment_image_alt', sanitize_text_field($response['alt_text']));
        }
        $post_update = array('ID' => $image_id);
        $has_post_update = false;
        if ($gen_title && ! empty($response['title']) && ($overwrite || ! $has_text($existing_title))) {
          $post_update['post_title'] = sanitize_text_field($response['title']);
          $has_post_update = true;
        }
        if ($gen_cap && ! empty($response['caption']) && ($overwrite || ! $has_text($existing_caption))) {
          $post_update['post_excerpt'] = sanitize_text_field($response['caption']);
          $has_post_update = true;
        }
        if ($gen_desc && ! empty($response['description']) && ($overwrite || ! $has_text($existing_description))) {
          $post_update['post_content'] = sanitize_textarea_field($response['description']);
          $has_post_update = true;
        }
        if ($has_post_update) wp_update_post($post_update);
      } else {
        if ($gen_alt && ! empty($response) && ($overwrite || ! $has_text($existing_alt))) {
          update_post_meta($image_id, '_wp_attachment_image_alt', sanitize_text_field($response));
        }
      }
    }

    private function save_and_continue_queue($status, $delay)
    {
      $total_processed = $status['processed_success'] + $status['processed_failed'];
      $status['percent'] = ($status['total'] > 0) ? round(($total_processed / $status['total']) * 100) : 100;
      if (count($status['log']) > 50) $status['log'] = array_slice($status['log'], -50);
      $timestamp = '[' . wp_date('H:i:s') . '] ';

      if (empty($status['queue']) || $status['percent'] >= 100) {
        $status['log'][] = $timestamp . '🎉 ' . __('Bulk generation complete.', 'wilderwoods-alttext');
        /* translators: %d: number of successfully processed images */
        $status['log'][] = $timestamp . '✅ ' . sprintf(__('Successful: %d', 'wilderwoods-alttext'), $status['processed_success']);
        /* translators: %d: number of failed images */
        $status['log'][] = $timestamp . '❌ ' . sprintf(__('Failed: %d', 'wilderwoods-alttext'), $status['processed_failed']);
        set_transient('wp_ai_alt_gen_bulk_running', $status, 24 * HOUR_IN_SECONDS);
        if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(self::ACTION_HOOK);
      } else {
        set_transient('wp_ai_alt_gen_bulk_running', $status, 24 * HOUR_IN_SECONDS);
        if (function_exists('as_schedule_single_action')) {
          as_schedule_single_action(time() + $delay, self::ACTION_HOOK, array(), 'wp-ai-alt-group');
          if (class_exists('ActionScheduler_QueueRunner')) ActionScheduler_QueueRunner::instance()->run('wp-ai-alt-group');
        } else {
          wp_schedule_single_event(time() + $delay, self::ACTION_HOOK);
        }
      }
    }

    private function complete_and_clean_transients()
    {
      delete_transient('wp_ai_alt_gen_bulk_running');
      if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(self::ACTION_HOOK);
    }

    public function ajax_retry_failed_images()
    {
      check_ajax_referer('wp_ai_alt_gen_bulk_nonce', 'nonce');
      if (! current_user_can('manage_options')) wp_send_json_error(array('message' => __('Unauthorized access.', 'wilderwoods-alttext')));
      if (! self::has_active_metadata_targets()) wp_send_json_error(array('message' => __('No metadata targets selected in settings.', 'wilderwoods-alttext')));

      $status = get_transient('wp_ai_alt_gen_bulk_running');
      if (! is_array($status) || empty($status['permanent_fails'])) wp_send_json_error(array('message' => __('No failed images available to retry.', 'wilderwoods-alttext')));

      // Guard against overlapping with a still-active main run — mirrors
      // the same protection ajax_start_background_job() already has.
      if (! empty($status['queue'])) {
        wp_send_json_error(array('message' => __('The current run has not finished yet. Please wait for it to complete or halt before retrying failed images.', 'wilderwoods-alttext')));
      }

      $failed_ids = $status['permanent_fails'];
      $structured_queue = array();
      foreach ($failed_ids as $id) $structured_queue[] = array('id' => absint($id), 'retry_count' => 0);

      $status_data = array(
        'total' => count($failed_ids),
        'processed_success' => 0,
        'processed_failed' => 0,
        'percent' => 0,
        'queue' => $structured_queue,
        'permanent_fails' => array(),
        'cancelled' => false,
        /* translators: %d: number of failed images being retried */
        'log' => array('[' . wp_date('H:i:s') . '] ' . sprintf(__('Retrying %d failed images...', 'wilderwoods-alttext'), count($failed_ids)))
      );

      set_transient('wp_ai_alt_gen_bulk_running', $status_data, 24 * HOUR_IN_SECONDS);
      if (function_exists('as_schedule_single_action')) {
        as_schedule_single_action(time() + 1, self::ACTION_HOOK, array(), 'wp-ai-alt-group');
        if (class_exists('ActionScheduler_QueueRunner')) ActionScheduler_QueueRunner::instance()->run('wp-ai-alt-group');
      } else {
        wp_schedule_single_event(time() + 1, self::ACTION_HOOK);
      }
      wp_send_json_success();
    }

    public function ajax_get_realtime_status()
    {
      check_ajax_referer('wp_ai_alt_gen_bulk_nonce', 'nonce');
      if (! current_user_can('manage_options')) wp_send_json_error(array('message' => 'Unauthorized'));

      $status = get_transient('wp_ai_alt_gen_bulk_running');
      if (! is_array($status)) wp_send_json_success(array('active' => false));

      $total_processed = $status['processed_success'] + $status['processed_failed'];
      $is_finished = empty($status['queue']) || $status['percent'] >= 100 || ! empty($status['cancelled']);

      // AUTO-SYNC: Periodically fetch fresh credit balance from Neon (every 5 minutes)
      $last_sync = get_transient('altcraft_last_neon_sync');
      if (! $last_sync || (time() - $last_sync) > 300) {
        if (class_exists('WP_AI_Alt_Gen_Admin_Settings')) {
          WP_AI_Alt_Gen_Admin_Settings::sync_site_status_with_neon(true);
          set_transient('altcraft_last_neon_sync', time(), 12 * HOUR_IN_SECONDS);
        }
      }

      wp_send_json_success(array(
        'active'            => ! $is_finished,
        'total'             => absint($status['total']),
        'processed'         => absint($total_processed),
        'processed_success' => absint($status['processed_success']),
        'processed_failed'  => absint($status['processed_failed']),
        'percent'           => absint($status['percent']),
        'has_fails'         => ! empty($status['permanent_fails']),
        'halted_no_credits' => ! empty($status['halted_no_credits']),
        'cancelled'         => ! empty($status['cancelled']),
        'credits_remaining' => (int) get_option('altcraft_credit_balance', 0),
        'log'               => array_map('sanitize_text_field', $status['log'])
      ));
    }

    public function ajax_cancel_bulk_queue()
    {
      check_ajax_referer('wp_ai_alt_gen_bulk_nonce', 'nonce');
      if (! current_user_can('manage_options')) wp_send_json_error(array('message' => 'Unauthorized'));

      if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(self::ACTION_HOOK);

      $transient = get_transient('wp_ai_alt_gen_bulk_running');
      $existing_log = (is_array($transient) && ! empty($transient['log'])) ? $transient['log'] : array();
      $existing_log[] = '[' . wp_date('H:i:s') . '] Queue cancelled by user.';
      delete_transient('wp_ai_alt_gen_bulk_running');

      $remaining_count = 0;
      if (class_exists('WP_AI_Alt_Gen_Bulk_Processor')) {
        $settings = get_option('wp_ai_alt_gen_settings', array('overwrite' => 'no'));
        $overwrite = isset($settings['overwrite']) ? $settings['overwrite'] : 'no';
        $remaining_count = count(WP_AI_Alt_Gen_Bulk_Processor::get_images_to_process($overwrite));
      }

      wp_send_json_success(array(
        'message' => 'Queue cancelled.',
        'remaining_count' => $remaining_count,
        'log' => array_map('sanitize_text_field', $existing_log),
      ));
    }
  }
  new WP_AI_Alt_Gen_Bulk_Worker();
}
