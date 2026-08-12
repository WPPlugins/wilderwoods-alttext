<?php

/**
 * Bulk Processor UI Controller & WP Admin Integration.
 *
 * @package WP_AI_Alt_Generator
 */

if (! defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

if (! class_exists('WP_AI_Alt_Gen_Bulk_Processor')) {
  class WP_AI_Alt_Gen_Bulk_Processor
  {
    public function __construct()
    {
      add_action('admin_menu', array($this, 'add_bulk_menu'));
      add_action('admin_enqueue_scripts', array($this, 'enqueue_bulk_assets'));

      // Inject media library hooks
      add_filter('manage_media_columns', array($this, 'add_ai_alt_column'));
      add_action('manage_media_custom_column', array($this, 'render_ai_alt_column_content'), 10, 2);
      add_filter('attachment_fields_to_edit', array($this, 'add_grid_view_sidebar_button'), 10, 2);
    }

    /**
     * Register menu page under Media > WilderWoods AltText
     */
    public function add_bulk_menu()
    {
      add_media_page(
        __('WilderWoods AltText', 'wilderwoods-alttext'),
        __('WilderWoods AltText', 'wilderwoods-alttext'),
        'manage_options',
        'wp-ai-alt-gen-bulk',
        array($this, 'render_bulk_page')
      );
    }

    /**
     * Load JS assets for Bulk Dashboard and Media Library screens
     */
    public function enqueue_bulk_assets($hook)
    {
      $allowed_hooks = array(
        'tools_page_wp-ai-alt-gen-bulk',
        'upload.php',
        'post.php',
        'post-new.php',
        'media_page_wp-ai-alt-gen-bulk',
      );

      if (! in_array($hook, $allowed_hooks, true)) {
        return;
      }

      wp_enqueue_script(
        'wp-ai-alt-gen-bulk-js',
        WP_AI_ALT_GEN_URL . 'admin/js/bulk-process.js',
        array('jquery'),
        WP_AI_ALT_GEN_VERSION,
        true
      );

      wp_localize_script('wp-ai-alt-gen-bulk-js', 'wpAiAltGenData', array(
        'ajax_url'           => admin_url('admin-ajax.php'),
        'nonce'              => wp_create_nonce('wp_ai_alt_gen_bulk_nonce'),
        'has_active_targets' => class_exists('WP_AI_Alt_Gen_Bulk_Worker') ? WP_AI_Alt_Gen_Bulk_Worker::has_active_metadata_targets() : true,
        'formatted_targets'  => $this->get_formatted_active_targets(),
        'credit_balance'     => (int) get_option('altcraft_credit_balance', 0),
        'account_initialized' => (bool) get_option('altcraft_account_initialized', false),
        'labels'             => array(
          'initializing' => __('Scheduling background server workers...', 'wilderwoods-alttext'),
          'complete'     => __('Bulk operations completed successfully!', 'wilderwoods-alttext'),
        ),
      ));
    }

    /**
     * Helper check to determine if the bulk background process is actively running.
     *
     * @return bool
     */
    private function is_bulk_queue_running()
    {
      $status = get_transient('wp_ai_alt_gen_bulk_running');
      return is_array($status) && ! empty($status['queue']) && (! isset($status['percent']) || $status['percent'] < 100);
    }

    /**
     * Helper query for matching attachments based on selected target metadata fields.
     *
     * @param string $overwrite 'yes' or 'no'
     * @return int[] Array of attachment post IDs
     */
    public static function get_images_to_process($overwrite = 'no')
    {
      // Guard Check: If worker helper exists and no metadata targets are selected, abort immediately.
      if (class_exists('WP_AI_Alt_Gen_Bulk_Worker') && ! WP_AI_Alt_Gen_Bulk_Worker::has_active_metadata_targets()) {
        return array();
      }

      $args = array(
        'post_type'      => 'attachment',
        'post_mime_type' => array('image/jpeg', 'image/png', 'image/webp'),
        'posts_per_page' => -1,
        'post_status'    => 'inherit',
        'fields'         => 'ids',
      );

      // If overwriting is enabled, process all candidate images directly
      if ('yes' === $overwrite) {
        return get_posts($args);
      }

      // Retrieve generation target settings
      $settings = get_option('wp_ai_alt_gen_settings', array());

      $gen_alt         = ! isset($settings['gen_alt_text']) || ! empty($settings['gen_alt_text']);
      $gen_title       = ! empty($settings['gen_title']);
      $gen_caption     = ! empty($settings['gen_caption']);
      $gen_description = ! empty($settings['gen_description']);

      // Double check fallback if helper wasn't available
      if (! $gen_alt && ! $gen_title && ! $gen_caption && ! $gen_description) {
        return array();
      }

      // Fetch candidate image IDs to check against enabled fields
      $candidate_ids = get_posts($args);
      if (empty($candidate_ids)) {
        return array();
      }

      $matching_ids = array();

      foreach ($candidate_ids as $id) {
        $needs_processing = false;

        // 1. Check Alt Text
        if ($gen_alt) {
          $alt = get_post_meta($id, '_wp_attachment_image_alt', true);
          if (empty($alt)) {
            $needs_processing = true;
          }
        }

        // 2. Check Title
        if (! $needs_processing && $gen_title) {
          $post = get_post($id);
          if ($post && empty(trim($post->post_title))) {
            $needs_processing = true;
          }
        }

        // 3. Check Caption
        if (! $needs_processing && $gen_caption) {
          $post = $post ?? get_post($id);
          if ($post && empty(trim($post->post_excerpt))) {
            $needs_processing = true;
          }
        }

        // 4. Check Description
        if (! $needs_processing && $gen_description) {
          $post = $post ?? get_post($id);
          if ($post && empty(trim($post->post_content))) {
            $needs_processing = true;
          }
        }

        if ($needs_processing) {
          $matching_ids[] = $id;
        }
      }

      return $matching_ids;
    }

    /**
     * Get array of active target field labels.
     *
     * @return string[]
     */
    private function get_active_target_labels()
    {
      $settings = get_option('wp_ai_alt_gen_settings', array());
      $labels   = array();

      if (! isset($settings['gen_alt_text']) || ! empty($settings['gen_alt_text'])) {
        $labels[] = __('alt text', 'wilderwoods-alttext');
      }
      if (! empty($settings['gen_title'])) {
        $labels[] = __('title', 'wilderwoods-alttext');
      }
      if (! empty($settings['gen_caption'])) {
        $labels[] = __('caption', 'wilderwoods-alttext');
      }
      if (! empty($settings['gen_description'])) {
        $labels[] = __('description', 'wilderwoods-alttext');
      }

      return $labels;
    }

    /**
     * Helper method to format active target fields for UI display
     *
     * @return string
     */
    private function get_formatted_active_targets()
    {
      $labels = $this->get_active_target_labels();
      return ! empty($labels) ? implode(', ', $labels) : __('none selected', 'wilderwoods-alttext');
    }

    /**
     * Render Bulk Dashboard HTML
     */
    public function render_bulk_page()
    {
      $settings       = get_option('wp_ai_alt_gen_settings', array('overwrite' => 'no'));
      $credit_balance = (int) get_option('altcraft_credit_balance', 0);
      $license_status = get_option('altcraft_license_status', '');
      $account_initialized = (bool) get_option('altcraft_account_initialized', false);
      $status         = get_transient('wp_ai_alt_gen_bulk_running');
      $is_running  = is_array($status);

      $is_completely_done = false;
      if ($is_running && (empty($status['queue']) || (isset($status['percent']) && $status['percent'] >= 100))) {
        $is_completely_done = true;
      }

      $image_ids = self::get_images_to_process($settings['overwrite'] ?? 'no');
      $count     = count($image_ids);

      $targets_text = $this->get_formatted_active_targets();
      $is_overwrite = isset($settings['overwrite']) && 'yes' === $settings['overwrite'];
?>
      <div class="wrap">
        <h1><?php esc_html_e('WilderWoods AltText - Bulk Generation', 'wilderwoods-alttext'); ?></h1>

        <div style="display: flex; align-items: center; justify-content: space-between; background: #fff; border: 1px solid #c3c4c7; border-left: 4px solid <?php echo esc_attr($credit_balance > 0 ? '#00a32a' : '#d63638'); ?>; padding: 14px 20px; margin: 16px 0; font-size: 15px;">
          <span>
            <strong id="wp-ai-alt-credits-value" style="font-size: 20px; vertical-align: middle;"><?php echo esc_html(number_format_i18n($credit_balance)); ?></strong>
            <span style="margin-left: 6px; vertical-align: middle;"><?php esc_html_e('WilderWoods AltText credits remaining', 'wilderwoods-alttext'); ?></span>
          </span>
          <a href="<?php echo esc_url(admin_url('options-general.php?page=wilderwoods-alttext')); ?>" class="button button-secondary">
            <?php esc_html_e('Buy Credits', 'wilderwoods-alttext'); ?>
          </a>
        </div>

        <?php if ($account_initialized && $credit_balance <= 0 && 'active' !== $license_status) : ?>
          <div class="notice notice-error">
            <p>
              <?php
              printf(
                /* translators: 1: opening HTML anchor tag with link to settings page, 2: closing HTML anchor tag */
                esc_html__('No credits available. Visit %1$sWilderWoods AltText Settings%2$s to check your connection or buy a credit pack.', 'wilderwoods-alttext'),
                '<a href="' . esc_url(admin_url('options-general.php?page=wilderwoods-alttext')) . '">',
                '</a>'
              ); ?>
            </p>
          </div>
        <?php else : ?>
          <div class="card" style="max-width: 600px; margin-top: 20px; padding: 20px;">
            <h2><?php esc_html_e('Background Queue Status', 'wilderwoods-alttext'); ?></h2>

            <div id="wp-ai-alt-gen-fresh-ui" style="<?php echo ($is_running && ! $is_completely_done) ? 'display:none;' : ''; ?>">
              <p><?php
                  /* translators: %d: number of matching images */
                  printf(wp_kses_post(__('Found <strong>%d</strong> images matching your target metadata criteria.', 'wilderwoods-alttext')), esc_html($count)); ?></p>

              <ul class="criteria-summary" style="margin: 0 0 20px 20px; list-style-type: disc; color: #50575e;">
                <li>
                  <strong><?php esc_html_e('Target Fields:', 'wilderwoods-alttext'); ?></strong>
                  <em><?php echo esc_html($targets_text); ?></em>
                </li>
                <li>
                  <strong><?php esc_html_e('Mode:', 'wilderwoods-alttext'); ?></strong>
                  <?php echo $is_overwrite ? esc_html__('Overwrite existing metadata', 'wilderwoods-alttext') : esc_html__('Fill missing metadata only', 'wilderwoods-alttext'); ?>
                </li>
              </ul>

              <button id="wp-ai-alt-gen-start" class="button button-primary button-large" <?php disabled($count, 0); ?>>
                <?php esc_html_e('Run Bulk Generation in Background', 'wilderwoods-alttext'); ?>
              </button>
            </div>

            <div id="wp-ai-alt-gen-active-ui" style="<?php echo ($is_running && ! $is_completely_done) ? 'display:block;' : 'display:none;'; ?>">
              <div id="wp-ai-alt-gen-progress-area">
                <div class="progress-bar-wrapper" style="background:#ccd0d4; height:20px; width:100%; border-radius:3px; overflow:hidden; margin-bottom:15px; margin-top:15px;">
                  <div id="wp-ai-alt-gen-bar" style="background:#2271b1; height:100%; width:<?php echo $is_running ? esc_attr($status['percent']) : '0'; ?>%; transition: width 0.4s ease;"></div>
                </div>
                <p id="wp-ai-alt-gen-status-text">
                  <?php if ($is_running) {
                    $total_processed = (isset($status['processed_success']) ? $status['processed_success'] : 0) + (isset($status['processed_failed']) ? $status['processed_failed'] : 0);
                    /* translators: 1: number processed, 2: total number, 3: percent complete */
                    printf(esc_html__('Optimizing images: %1$d of %2$d complete (%3$d%%)...', 'wilderwoods-alttext'), absint($total_processed), absint($status['total']), absint($status['percent']));
                  } ?>
                </p>
                <p class="description" style="color: green; margin-bottom: 15px;">
                  ℹ <?php esc_html_e('This task runs silently on the server. You can safely close this tab or navigate away.', 'wilderwoods-alttext'); ?>
                </p>
                <button id="wp-ai-alt-gen-cancel" class="button button-link" style="color:#d63638; padding:0; font-weight: bold;">
                  <?php esc_html_e('Terminate Background Queue', 'wilderwoods-alttext'); ?>
                </button>
              </div>

              <div id="wp-ai-alt-gen-summary-view" style="display: none; padding-top: 5px;"></div>
            </div>
          </div>

          <div id="wp-ai-alt-gen-log-box" style="<?php echo ($is_running && ! $is_completely_done) ? 'display:block;' : 'display:none;'; ?> max-width: 600px; margin-top: 20px;">
            <h3><?php esc_html_e('Recent Worker Operations Activity Log', 'wilderwoods-alttext'); ?></h3>
            <div id="wp-ai-alt-gen-log" style="background:#fff; border:1px solid #ccd0d4; height:180px; overflow-y:scroll; padding:10px; font-family:monospace; border-radius:3px;">
              <?php if ($is_running && ! empty($status['log'])) {
                foreach ($status['log'] as $log_line) {
                  echo '<p style="color:#50575e; margin: 4px 0; border-bottom:1px solid #f0f0f1; padding-bottom:2px;">' . esc_html($log_line) . '</p>';
                }
              } ?>
            </div>
          </div>

          <?php
          if ($is_completely_done) {
            delete_transient('wp_ai_alt_gen_bulk_running');
          }
          ?>
        <?php endif; ?>
      </div>
<?php
    }

    /**
     * Add list table column. WordPress does not escape column header
     * text, so we can safely include a second, smaller line here showing
     * live status instead of repeating it in every row.
     */
    public function add_ai_alt_column($posts_columns)
    {
      $credit_balance = (int) get_option('altcraft_credit_balance', 0);
      $targets_text   = $this->get_formatted_active_targets();
      $settings_url   = esc_url(admin_url('options-general.php?page=wilderwoods-alttext'));

      $label  = esc_html__('Alt Text', 'wilderwoods-alttext');
      $label .= '<br /><span style="font-weight:400; font-style:italic; font-size:11px; color:#646970;">';
      $label .= esc_html(sprintf(
        /* translators: %s: comma-separated list of active target field names */
        __('Target: %s', 'wilderwoods-alttext'),
        $targets_text
      ));
      $label .= ' &middot; <strong class="wp-ai-alt-list-credits-value">' . esc_html(number_format_i18n($credit_balance)) . '</strong> ' . esc_html__('credits left', 'wilderwoods-alttext');
      $label .= ' &middot; <a href="' . $settings_url . '" style="font-style: normal;">' . esc_html__('Buy Credits', 'wilderwoods-alttext') . '</a>';
      $label .= '</span>';

      $posts_columns['wp_ai_alt_col'] = $label;
      return $posts_columns;
    }

    /**
     * Render content for list table column (Media Library - List View)
     */
    public function render_ai_alt_column_content($column_name, $post_id)
    {
      if ('wp_ai_alt_col' !== $column_name) {
        return;
      }
      if (! wp_attachment_is_image($post_id)) {
        echo '—';
        return;
      }

      $current_alt   = get_post_meta($post_id, '_wp_attachment_image_alt', true);
      $is_running    = $this->is_bulk_queue_running();

      echo '<div class="wp-ai-alt-row-wrapper" data-image-id="' . esc_attr($post_id) . '">';
      echo '<p class="wp-ai-current-alt-text" style="font-style:italic; margin:0 0 8px 0; color:#50575e;">';
      echo ! empty($current_alt) ? esc_html($current_alt) : '<span style="color:#d63638;">' . esc_html__('[Missing Alt Text]', 'wilderwoods-alttext') . '</span>';
      echo '</p>';
      echo '<button class="button button-secondary button-small wp-ai-single-generate-btn"';
      if ($is_running) {
        echo ' disabled title="' . esc_attr__('Bulk queue is currently running.', 'wilderwoods-alttext') . '"';
      }
      echo '>';
      echo esc_html__('✨ Generate Alt Text', 'wilderwoods-alttext');
      echo '</button>';
      echo '</div>';
    }

    /**
     * Render sidebar trigger field for Grid View modal (Media Library - Grid View)
     */
    public function add_grid_view_sidebar_button($form_fields, $post)
    {
      if (! wp_attachment_is_image($post->ID)) {
        return $form_fields;
      }

      $is_running    = $this->is_bulk_queue_running();
      $disabled_attr = $is_running ? ' disabled' : '';
      $credit_balance = (int) get_option('altcraft_credit_balance', 0);

      $helper_text = $is_running
        ? __('bulk queue is currently running', 'wilderwoods-alttext')
        : sprintf(
          /* translators: %s: comma-separated list of active target field names */
          __('Target fields: %s', 'wilderwoods-alttext'),
          $this->get_formatted_active_targets()
        );

      $html  = '<div class="wp-ai-alt-row-wrapper" data-image-id="' . esc_attr($post->ID) . '" style="margin-top: 5px;">';
      $html .= '<div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">';
      $html .= '<button type="button" class="button button-secondary button-small wp-ai-grid-generate-btn"' . $disabled_attr . '>' . esc_html__('✨ Generate Alt Text', 'wilderwoods-alttext') . '</button>';
      $html .= '<span class="wp-ai-target-fields-label" style="font-size:12px; color:#646970;">';
      $html .= '<em>- ' . esc_html($helper_text) . '</em>';
      $html .= '</span>';
      $html .= '<span class="wp-ai-grid-spinner" style="display:none; color: #646970;">' . esc_html__('Analyzing image...', 'wilderwoods-alttext') . '</span>';
      $html .= '</div>';
      $html .= '<p class="wp-ai-grid-credits-text" style="margin: 4px 0 0 0; font-size: 12px; color: #646970;">';
      $html .= sprintf(
        /* translators: %s: number of credits remaining, wrapped in a span for live updates */
        esc_html__('%s credits left', 'wilderwoods-alttext'),
        '<span class="wp-ai-grid-credits-number">' . esc_html($credit_balance) . '</span>'
      );
      $html .= '</p>';
      $html .= '</div>';

      $form_fields['wp_ai_alt_grid_trigger'] = array(
        'label' => __('WilderWoods AltText AI', 'wilderwoods-alttext'),
        'input' => 'html',
        'html'  => $html,
      );
      return $form_fields;
    }
  }

  new WP_AI_Alt_Gen_Bulk_Processor();
}
