<?php

/**
 * Single Image On-Demand AJAX Processor.
 *
 * @package WP_AI_Alt_Generator
 */

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

if (! class_exists('WP_AI_Alt_Gen_Single_Image')) {
    class WP_AI_Alt_Gen_Single_Image
    {
        public function __construct()
        {
            add_action('wp_ajax_wp_ai_alt_gen_process_image', array($this, 'ajax_process_single_image'));
        }

        /**
         * AJAX Endpoint: Processes individual image generation instantly
         */
        public function ajax_process_single_image()
        {
            check_ajax_referer('wp_ai_alt_gen_bulk_nonce', 'nonce');

            if (! current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('Unauthorized access.', 'wilderwoods-alttext')));
            }

            // Early bailout if no metadata target fields are enabled in settings
            if (class_exists('WP_AI_Alt_Gen_Bulk_Worker') && ! WP_AI_Alt_Gen_Bulk_Worker::has_active_metadata_targets()) {
                wp_send_json_error(array('message' => __('No metadata targets (Alt, Title, Caption, Description) selected in settings.', 'wilderwoods-alttext')));
            }

            $image_id = isset($_POST['image_id']) ? absint($_POST['image_id']) : 0;
            if (! $image_id || ! wp_attachment_is_image($image_id)) {
                wp_send_json_error(array('message' => __('Invalid Image ID.', 'wilderwoods-alttext')));
            }

            $image_url = wp_get_attachment_image_url($image_id, 'large');
            if (! $image_url) {
                $image_url = wp_get_attachment_image_url($image_id, 'medium_large');
            }
            if (! $image_url) {
                $image_url = wp_get_attachment_url($image_id);
            }

            $site_context = class_exists('WP_AI_Alt_Gen_Context_Builder')
                ? WP_AI_Alt_Gen_Context_Builder::get_site_context()
                : '';

            $response = '';
            if (class_exists('WP_AI_Alt_Gen_Gemini_Adapter')) {
                $response = WP_AI_Alt_Gen_Gemini_Adapter::generate_alt_text($image_id, $image_url, $site_context);
            }

            if (is_wp_error($response)) {
                wp_send_json_error(array('message' => $response->get_error_message()));
            }

            if (empty($response)) {
                wp_send_json_error(array('message' => __('Empty descriptive text response received from AI service.', 'wilderwoods-alttext')));
            }

            // Handle both structured array and legacy string responses seamlessly
            $data = is_array($response) ? $response : array('alt_text' => $response);

            $settings = get_option('wp_ai_alt_gen_settings', array());

            // Target flags
            $gen_alt   = ! isset($settings['gen_alt_text']) || ! empty($settings['gen_alt_text']);
            $gen_title = ! empty($settings['gen_title']);
            $gen_cap   = ! empty($settings['gen_caption']);
            $gen_desc  = ! empty($settings['gen_description']);

            $post_update = array('ID' => $image_id);
            $update_post = false;

            // Single image actions ALWAYS overwrite target fields
            // 1. Alt Text (_wp_attachment_image_alt)
            if ($gen_alt && ! empty($data['alt_text'])) {
                update_post_meta($image_id, '_wp_attachment_image_alt', sanitize_text_field($data['alt_text']));
            }

            // 2. Title (post_title)
            if ($gen_title && ! empty($data['title'])) {
                $post_update['post_title'] = sanitize_text_field($data['title']);
                $update_post               = true;
            }

            // 3. Caption (post_excerpt)
            if ($gen_cap && ! empty($data['caption'])) {
                $post_update['post_excerpt'] = sanitize_text_field($data['caption']);
                $update_post                 = true;
            }

            // 4. Description (post_content)
            if ($gen_desc && ! empty($data['description'])) {
                $post_update['post_content'] = sanitize_textarea_field($data['description']);
                $update_post                 = true;
            }

            if ($update_post) {
                wp_update_post($post_update);
            }

            wp_send_json_success(array(
                'image_id'         => $image_id,
                'filename'         => basename($image_url),
                'alt_text'         => get_post_meta($image_id, '_wp_attachment_image_alt', true),
                'title'            => get_the_title($image_id),
                'caption'          => get_post_field('post_excerpt', $image_id),
                'description'      => get_post_field('post_content', $image_id),
                'remaining_credits' => isset($data['_remaining_credits']) ? $data['_remaining_credits'] : null,
            ));
        }
    }

    new WP_AI_Alt_Gen_Single_Image();
}
