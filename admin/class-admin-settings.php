<?php

/**
 * Handles the Plugin Settings Page, Account Sync Key management, and Neon Cloud sync.
 *
 * @package     WP_AI_Alt_Generator
 */

if (! defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

if (! class_exists('WP_AI_Alt_Gen_Admin_Settings')) {

  class WP_AI_Alt_Gen_Admin_Settings
  {

    /**
     * Set your live Vercel Serverless API URL here
     */
    private const ALTCRAFT_API_ENDPOINT = 'https://alt-text-api.vercel.app/api/alt-text';

    /**
     * Freemius product ID (from the main plugin file's fs_dynamic_init call).
     */
    private const FREEMIUS_PRODUCT_ID = '35375';

    /**
     * Credit pack plans: plan_id => [pricing_id, credits, display price]
     */
    private const CREDIT_PACKS = array(
      '59410' => array('pricing_id' => '79340', 'credits' => 100, 'price' => '$3'),
      '58265' => array('pricing_id' => '78309', 'credits' => 200, 'price' => '$5'),
      '58285' => array('pricing_id' => '78318', 'credits' => 500, 'price' => '$10'),
      '58289' => array('pricing_id' => '78322', 'credits' => 1000, 'price' => '$18'),
      '58290' => array('pricing_id' => '78324', 'credits' => 5000, 'price' => '$70'),
    );

    /**
     * Initialize the class and hooks.
     */
    public function __construct()
    {
      add_action('admin_menu', array($this, 'add_settings_menu'));
      add_action('admin_init', array($this, 'register_plugin_settings'));
      add_action('admin_init', array($this, 'maybe_handle_sync_key_update'));
      add_action('wp_ajax_altcraft_claim_purchase', array($this, 'ajax_claim_purchase'));

      // Enqueue the external checkout script securely
      add_action('admin_enqueue_scripts', array($this, 'enqueue_checkout_assets'));
    }

    /**
     * Enqueue the checkout script securely on the settings page only.
     * This prevents Content Security Policy (CSP) violations from inline scripts.
     */
    public function enqueue_checkout_assets($hook)
    {
      // Only load on our specific settings page
      if ('settings_page_wilderwoods-alttext' !== $hook) {
        return;
      }

      // 1. Enqueue the official Freemius Checkout SDK
      wp_enqueue_script(
        'freemius-checkout-sdk',
        'https://checkout.freemius.com/js/v1/',
        array(),
        '1.0',
        true // Load in footer
      );

      // 2. Enqueue our custom external checkout handler
      wp_enqueue_script(
        'altcraft-checkout-js',
        WP_AI_ALT_GEN_URL . 'admin/js/checkout.js',
        array('freemius-checkout-sdk'), // Depend on the SDK loading first
        WP_AI_ALT_GEN_VERSION,
        true // Load in footer
      );

      // 3. Enqueue settings page UI handler
      wp_enqueue_script(
        'altcraft-settings-js',
        WP_AI_ALT_GEN_URL . 'admin/js/admin-settings.js',
        array(), // No dependencies needed
        WP_AI_ALT_GEN_VERSION,
        true // Load in footer
      );

      // 4. Safely pass PHP variables to the external JS file
      wp_localize_script('altcraft-checkout-js', 'altcraftCheckoutData', array(
        'claimNonce' => wp_create_nonce('altcraft_claim_purchase_nonce'),
        'ajaxUrl'    => admin_url('admin-ajax.php'),
        'productId'  => self::FREEMIUS_PRODUCT_ID,
        'publicKey'  => 'pk_679957e99dc06c37940fc223e89cb',
      ));
    }

    /**
     * AJAX: records a purchase claim (sync_key <-> license_id) the moment
     * Freemius's embedded Checkout reports success client-side. This does
     * NOT grant credits by itself — it only lets the webhook (the
     * authoritative, server-to-server confirmation) know which account a
     * given license_id belongs to once it arrives.
     */
    public function ajax_claim_purchase()
    {
      check_ajax_referer('altcraft_claim_purchase_nonce', 'nonce');

      if (! current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('Unauthorized.', 'wilderwoods-alttext')));
      }

      $license_id = isset($_POST['license_id']) ? sanitize_text_field(wp_unslash($_POST['license_id'])) : '';
      if (empty($license_id)) {
        wp_send_json_error(array('message' => __('Missing license_id.', 'wilderwoods-alttext')));
      }

      $sync_key = WP_AI_Alt_Gen_Sync_Key::get_key();

      $response = wp_remote_post('https://alt-text-api.vercel.app/api/checkout/claim-purchase', array(
        'timeout'   => 8,
        'sslverify' => true,
        'headers'   => array('Content-Type' => 'application/json'),
        'body'      => wp_json_encode(array('sync_key' => $sync_key, 'license_id' => $license_id)),
      ));

      if (is_wp_error($response)) {
        wp_send_json_error(array('message' => $response->get_error_message()));
      }

      $data = json_decode(wp_remote_retrieve_body($response), true);
      if (empty($data['success'])) {
        wp_send_json_error(array('message' => $data['message'] ?? __('Could not register the purchase claim.', 'wilderwoods-alttext')));
      }

      wp_send_json_success();
    }

    /**
     * Create the menu entry under Settings > WilderWoods AltText
     */
    public function add_settings_menu()
    {
      add_options_page(
        __('WilderWoods AltText Settings', 'wilderwoods-alttext'),
        __('WilderWoods AltText Settings', 'wilderwoods-alttext'),
        'manage_options',
        'wilderwoods-alttext',
        array($this, 'render_settings_page')
      );
    }

    /**
     * Register the settings group using native WordPress Settings API.
     * This only ever covers the generation/overwrite preferences — the
     * account sync key is handled by its own dedicated mini-form/handler
     * below so it can be updated independently (e.g. pasting in a key
     * from another site) without interfering with the Settings API flow.
     */
    public function register_plugin_settings()
    {
      register_setting(
        'wp_ai_alt_gen_settings_group',
        'wp_ai_alt_gen_settings',
        array(
          'type'              => 'array',
          'sanitize_callback' => array($this, 'sanitize_settings'),
        )
      );
    }

    /**
     * Handles the "paste a sync key from another site" mini-form.
     * Deliberately separate from the Settings API so it can be
     * submitted/redirected independently of the generation preferences.
     */
    public function maybe_handle_sync_key_update()
    {
      if (empty($_POST['altcraft_sync_key_submit'])) {
        return;
      }

      check_admin_referer('altcraft_sync_key_action', 'altcraft_sync_key_nonce');

      if (! current_user_can('manage_options')) {
        return;
      }

      $submitted = isset($_POST['altcraft_sync_key']) ? sanitize_text_field(wp_unslash($_POST['altcraft_sync_key'])) : '';
      $saved     = WP_AI_Alt_Gen_Sync_Key::set_key($submitted);

      // CRITICAL FIX: Only register with the cloud when the user explicitly submits the form
      if ($saved && class_exists('WP_AI_Alt_Gen_Sync_Key')) {
        WP_AI_Alt_Gen_Sync_Key::ensure_account_registered();
      }

      $redirect_args = array(
        'page'                => 'wilderwoods-alttext',
        'altcraft_sync_saved' => $saved ? '1' : '0',
      );

      wp_safe_redirect(add_query_arg($redirect_args, admin_url('options-general.php')));
      exit;
    }

    /**
     * Sync with Neon via Vercel endpoint to get live status and credit balance.
     */
    public static function sync_site_status_with_neon($force_refresh = false)
    {
      $sync_key = WP_AI_Alt_Gen_Sync_Key::get_key();
      $domain = wp_parse_url(get_site_url(), PHP_URL_HOST) ?? 'localhost';

      // Check transient cache to prevent hitting Vercel/Neon on every page render
      if (! $force_refresh) {
        $cached_credits = get_transient('altcraft_credit_balance_cache');
        if ($cached_credits !== false) {
          return array(
            'success'           => true,
            'status'            => get_option('altcraft_license_status', 'active'),
            'remaining_credits' => (int) $cached_credits,
          );
        }
      }

      // Send clean ping request to Vercel/Neon
      $response = wp_remote_post(self::ALTCRAFT_API_ENDPOINT, array(
        'timeout' => 10,
        'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
        'body'    => wp_json_encode(array(
          'sync_key'  => $sync_key,
          'domain'    => $domain,
          'ping_only' => true,
        )),
      ));

      if (is_wp_error($response)) {
        update_option('altcraft_license_status', 'error');
        return array('success' => false, 'message' => $response->get_error_message());
      }

      $data = json_decode(wp_remote_retrieve_body($response), true);

      if (! empty($data['success'])) {
        $credits = isset($data['remaining_credits']) ? (int) $data['remaining_credits'] : 0;

        update_option('altcraft_credit_balance', $credits);
        update_option('altcraft_license_status', 'active');
        set_transient('altcraft_credit_balance_cache', $credits, 12 * HOUR_IN_SECONDS);

        return array(
          'success'           => true,
          'status'            => 'active',
          'remaining_credits' => $credits,
        );
      }

      update_option('altcraft_license_status', 'inactive');
      return array('success' => false, 'message' => $data['message'] ?? 'Unable to connect to Neon');
    }

    /**
     * Sanitize input data strictly before it touches the database
     */
    public function sanitize_settings($input)
    {
      $sanitized = array();

      // Overwrite mode radio toggle
      $sanitized['overwrite'] = (isset($input['overwrite']) && 'yes' === $input['overwrite']) ? 'yes' : 'no';

      // Sanitize metadata checkboxes (1 or 0)
      $sanitized['gen_alt_text']    = ! empty($input['gen_alt_text']) ? 1 : 0;
      $sanitized['gen_title']       = ! empty($input['gen_title']) ? 1 : 0;
      $sanitized['gen_caption']     = ! empty($input['gen_caption']) ? 1 : 0;
      $sanitized['gen_description'] = ! empty($input['gen_description']) ? 1 : 0;

      // Language settings
      $choice = isset($input['language_choice']) ? sanitize_text_field($input['language_choice']) : 'site';
      if ($choice === 'custom') {
          $custom_lang = isset($input['custom_language']) ? sanitize_text_field($input['custom_language']) : '';
          // If they selected custom but left it blank, safely fallback to site default
          $sanitized['language'] = ! empty($custom_lang) ? $custom_lang : 'site';
      } else {
          $sanitized['language'] = $choice;
      }

      return $sanitized;
    }

    /**
     * Render the HTML Form for the Admin Configuration View
     */
    public function render_settings_page()
    {
      $sync_key    = WP_AI_Alt_Gen_Sync_Key::get_key();

      // CRITICAL FIX: Removed automatic registration on page load.
      // Connection is now explicitly triggered by the user submitting the form below.

      $sync_result = self::sync_site_status_with_neon(true);

      $options = get_option('wp_ai_alt_gen_settings', array(
        'overwrite'       => 'no',
        'gen_alt_text'    => 1, // Default ON
        'gen_title'       => 0, // Default OFF
        'gen_caption'     => 0, // Default OFF
        'gen_description' => 0, // Default OFF
        'language'        => 'site', // Default to site language
      ));

      // Map WP locale to a readable language name for the UI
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
      $site_lang = $locale_map[$locale] ?? 'English';
      
      $saved_language = $options['language'] ?? 'site';
      $predefined_languages = array('English', 'Dutch', 'French', 'German', 'Italian', 'Portuguese', 'Spanish', 'Chinese', 'Japanese', 'Korean', 'Arabic', 'Afrikaans');
      
      // Determine current choice for UI state (to pre-select the dropdown and show/hide custom input)
      $current_choice = 'site';
      if ($saved_language === 'site') {
          $current_choice = 'site';
      } elseif (in_array($saved_language, $predefined_languages, true)) {
          $current_choice = $saved_language;
      } else {
          $current_choice = 'custom';
      }
?>
      <div class="wrap">
        <h1><?php esc_html_e('WilderWoods AltText - Settings', 'wilderwoods-alttext'); ?></h1>
        <p><?php esc_html_e('Configure image metadata options and manage your account.', 'wilderwoods-alttext'); ?></p>

        <?php
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag from our own redirect in maybe_handle_sync_key_update(), which already verified the nonce before this flag was ever set; same pattern as WP core's own ?settings-updated=true.
        if (isset($_GET['altcraft_sync_saved'])) : ?>
          <?php
          // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see justification above.
          if ('1' === $_GET['altcraft_sync_saved']) : ?>
            <div class="notice notice-success is-dismissible">
              <p><?php esc_html_e('Account Sync Key updated.', 'wilderwoods-alttext'); ?></p>
            </div>
          <?php else : ?>
            <div class="notice notice-error is-dismissible">
              <p><?php esc_html_e('That key contained no valid characters and was not saved.', 'wilderwoods-alttext'); ?></p>
            </div>
          <?php endif; ?>
        <?php endif; ?>

        <!-- Account Sync Key: its own small form, independent of the Settings API -->
        <div class="card" style="max-width: 800px; padding: 20px; margin-bottom: 20px;">
          <h2><?php esc_html_e('Account Sync Key', 'wilderwoods-alttext'); ?></h2>
          <p class="description">
            <?php esc_html_e('This key was generated automatically and controls your shared credit balance. Copy it into the plugin on another site to share the same credit pool there - no account or sign-up required.', 'wilderwoods-alttext'); ?>
          </p>

          <p style="margin-top: 8px;">
            <?php if (! empty($sync_result['success']) && ($sync_result['status'] ?? '') === 'active') : ?>
              <span style="color: #46b450; font-weight: 600; font-size: 14px;">
                ✓ <?php
                  /* translators: %d: number of remaining credits */
                  printf(esc_html__('Connected. Remaining Credits: %d', 'wilderwoods-alttext'), intval($sync_result['remaining_credits'] ?? 0)); ?>
              </span>
            <?php else : ?>
              <span style="color: #d63638; font-weight: 600;">
                ✕ <?php esc_html_e('Not connected to WilderWoods AltText Cloud. Check your connection or the key below.', 'wilderwoods-alttext'); ?>
              </span>
            <?php endif; ?>
          </p>

          <form method="post" action="" autocomplete="off">
            <?php wp_nonce_field('altcraft_sync_key_action', 'altcraft_sync_key_nonce'); ?>

            <p class="description" style="margin-bottom: 12px; background: #f0f6fc; padding: 12px; border-left: 3px solid #2271b1; border-radius: 4px; display: flex; align-items: flex-start;">
              <span class="dashicons dashicons-info" style="color: #2271b1; margin-right: 8px; margin-top: 2px; flex-shrink: 0;"></span>
              <span><?php esc_html_e('Clicking \'Save and Connect\' below registers this site with WilderWoods AltText Cloud to manage your credit balance and generate metadata.', 'wilderwoods-alttext'); ?></span>
            </p>

            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
              <input
                type="password"
                id="altcraft_sync_key"
                name="altcraft_sync_key"
                value="<?php echo esc_attr($sync_key); ?>"
                class="regular-text"
                autocomplete="new-password"
                aria-label="<?php esc_attr_e('Account Sync Key', 'wilderwoods-alttext'); ?>"
                style="font-family: monospace; width: 55%; min-width: 260px;" />

              <button type="button" class="button" id="altcraft-toggle-key" style="min-width: 90px; text-align: center; display: inline-flex; align-items: center; justify-content: center; gap: 4px;">
                <span class="dashicons dashicons-visibility" style="line-height: 1;"></span>
                <span class="altcraft-toggle-text"><?php esc_html_e('Show', 'wilderwoods-alttext'); ?></span>
              </button>

              <button type="button" class="button" id="altcraft-copy-key" style="min-width: 90px; text-align: center; display: inline-flex; align-items: center; justify-content: center; gap: 4px;">
                <span class="dashicons dashicons-clipboard" style="line-height: 1;"></span>
                <span class="altcraft-copy-text"><?php esc_html_e('Copy', 'wilderwoods-alttext'); ?></span>
              </button>
            </div>

            <?php submit_button(__('Save Key & Connect to Cloud', 'wilderwoods-alttext'), 'primary', 'altcraft_sync_key_submit', false, 'style="margin-top: 10px;"'); ?>

            <p class="description" style="margin-top: 8px;">
              <?php esc_html_e('Only change this if you are intentionally linking this site to a credit pool from another site.', 'wilderwoods-alttext'); ?>
              <span style="color: #b26200; font-weight: 600;">
                <?php esc_html_e('Always save your original sync key somewhere safe before replacing it.', 'wilderwoods-alttext'); ?>
              </span>
            </p>
          </form>
          <?php
          // Check if the site is actively connected to the cloud
          $is_connected = ! empty($sync_result['success']) && ($sync_result['status'] ?? '') === 'active';
          ?>

          <p style="margin-top: 25px; padding-top: 20px; border-top: 1px solid #ccc; margin-bottom: 4px;"><strong><?php esc_html_e('Buy Credits', 'wilderwoods-alttext'); ?></strong></p>
          <p class="description" style="margin-bottom: 10px;">
            <?php esc_html_e('Opens Freemius Checkout. Use your own email at checkout - credits are added to this Sync Key automatically once payment completes.', 'wilderwoods-alttext'); ?>
          </p>
          <p id="altcraft-buy-credits-error" class="notice notice-warning" style="display:none; padding: 8px 12px;">
            <?php esc_html_e('Freemius Checkout is still loading. Please wait a moment and try again.', 'wilderwoods-alttext'); ?>
          </p>
          <p>
            <?php foreach (self::CREDIT_PACKS as $plan_id => $pack) : ?>
              <button
                type="button"
                class="button button-primary altcraft-buy-credits-btn"
                data-plan-id="<?php echo esc_attr($plan_id); ?>"
                data-pricing-id="<?php echo esc_attr($pack['pricing_id']); ?>"
                <?php echo ! $is_connected ? 'disabled="disabled" style="margin-right: 8px; margin-bottom: 6px; opacity: 0.5; cursor: not-allowed;"' : 'style="margin-right: 8px; margin-bottom: 6px;"'; ?>>
                <?php
                /* translators: 1: number of credits, 2: price */
                printf(esc_html__('%1$s credits - %2$s', 'wilderwoods-alttext'), esc_html(number_format_i18n($pack['credits'])), esc_html($pack['price'])); ?>
              </button>
            <?php endforeach; ?>
          </p>

          <!-- User-friendly delay notification -->
          <p class="description" style="margin-bottom: 12px; background: #f0f6fc; padding: 12px; border-left: 3px solid #2271b1; border-radius: 4px; display: flex; align-items: flex-start;">
            <span class="dashicons dashicons-info" style="color: #2271b1; margin-right: 8px; margin-top: 2px; flex-shrink: 0;"></span>
            <span><?php esc_html_e('Please note: After a successful purchase, it can take 1–2 minutes for your new credits to securely sync and appear in your balance. If you don\'t see them immediately, simply refresh this page.', 'wilderwoods-alttext'); ?></span>
          </p>
        </div>

        <!-- Core Plugin Options Form -->
        <form method="post" action="options.php">
          <?php
          // Outputs structural form security nonces automatically
          settings_fields('wp_ai_alt_gen_settings_group');
          ?>

          <table class="form-table" role="presentation">
            <!-- Metadata Fields to Generate Checkboxes -->
            <tr>
              <th scope="row"><?php esc_html_e('Metadata Fields to Generate', 'wilderwoods-alttext'); ?></th>
              <td>
                <fieldset>
                  <label for="gen_alt_text">
                    <input type="checkbox" id="gen_alt_text" name="wp_ai_alt_gen_settings[gen_alt_text]" value="1" <?php checked($options['gen_alt_text'] ?? 1, 1); ?> />
                    <strong><?php esc_html_e('Generate Alt Text', 'wilderwoods-alttext'); ?></strong>
                  </label><br />

                  <label for="gen_title">
                    <input type="checkbox" id="gen_title" name="wp_ai_alt_gen_settings[gen_title]" value="1" <?php checked($options['gen_title'] ?? 0, 1); ?> />
                    <?php esc_html_e('Generate Title', 'wilderwoods-alttext'); ?>
                  </label><br />

                  <label for="gen_caption">
                    <input type="checkbox" id="gen_caption" name="wp_ai_alt_gen_settings[gen_caption]" value="1" <?php checked($options['gen_caption'] ?? 0, 1); ?> />
                    <?php esc_html_e('Generate Caption', 'wilderwoods-alttext'); ?>
                  </label><br />

                  <label for="gen_description">
                    <input type="checkbox" id="gen_description" name="wp_ai_alt_gen_settings[gen_description]" value="1" <?php checked($options['gen_description'] ?? 0, 1); ?> />
                    <?php esc_html_e('Generate Description', 'wilderwoods-alttext'); ?>
                  </label>
                  <p class="description" style="margin-top: 8px; color: #646970;"><?php esc_html_e('Select which WordPress attachment fields the AI should generate and populate.', 'wilderwoods-alttext'); ?></p>
                </fieldset>
              </td>
            </tr>

            <!-- Generation Language -->
            <tr>
              <th scope="row"><?php esc_html_e('Generation Language', 'wilderwoods-alttext'); ?></th>
              <td>
                <select name="wp_ai_alt_gen_settings[language_choice]" id="wp_ai_alt_language_choice" class="regular-text">
                  <option value="site" <?php selected($current_choice, 'site'); ?>>
                    <?php echo esc_html($site_lang . ' (' . __('Site language', 'wilderwoods-alttext') . ')'); ?>
                  </option>
                  <?php foreach ($predefined_languages as $lang) : ?>
                    <option value="<?php echo esc_attr($lang); ?>" <?php selected($current_choice, $lang); ?>>
                      <?php echo esc_html($lang); ?>
                    </option>
                  <?php endforeach; ?>
                  <option value="custom" <?php selected($current_choice, 'custom'); ?>>
                    <?php esc_html_e('Custom language...', 'wilderwoods-alttext'); ?>
                  </option>
                </select>
                
                <input 
                  type="text" 
                  name="wp_ai_alt_gen_settings[custom_language]" 
                  id="wp_ai_alt_custom_language" 
                  class="regular-text" 
                  value="<?php echo esc_attr($current_choice === 'custom' ? $saved_language : ''); ?>" 
                  placeholder="<?php esc_attr_e('e.g. Welsh, Klingon', 'wilderwoods-alttext'); ?>" 
                  style="<?php echo $current_choice === 'custom' ? 'display:inline-block; margin-top:8px;' : 'display:none; margin-top:8px;'; ?>" 
                />
                
                <p class="description" style="margin-top: 8px; color: #646970;">
                  <?php esc_html_e('Choose the language for generated metadata. Defaults to your WordPress site language.', 'wilderwoods-alttext'); ?>
                </p>
              </td>
            </tr>

            <!-- Overwrite Settings Radio Toggles -->
            <tr>
              <th scope="row"><?php esc_html_e('Bulk Processing Engine Behavior', 'wilderwoods-alttext'); ?></th>
              <td>
                <fieldset>
                  <label for="overwrite_no">
                    <input type="radio" id="overwrite_no" name="wp_ai_alt_gen_settings[overwrite]" value="no" <?php checked($options['overwrite'] ?? 'no', 'no'); ?> />
                    <strong><?php esc_html_e('Only update missing metadata (Highly Recommended)', 'wilderwoods-alttext'); ?></strong>
                  </label>
                  <p class="description" style="margin: 0 0 15px 24px; color: #646970;"><?php esc_html_e('Protects human curation. Safely skips fields that already contain written text.', 'wilderwoods-alttext'); ?></p>

                  <label for="overwrite_yes">
                    <input type="radio" id="overwrite_yes" name="wp_ai_alt_gen_settings[overwrite]" value="yes" <?php checked($options['overwrite'] ?? 'no', 'yes'); ?> />
                    <strong style="color: #bc0b0b;"><?php esc_html_e('Force overwrite all existing metadata across selected options', 'wilderwoods-alttext'); ?></strong>
                  </label>
                  <p class="description" style="margin: 0 0 5px 24px; color: #646970;"><?php esc_html_e('Warning: This will force the cloud AI to re-describe and overwrite existing metadata fields on every image.', 'wilderwoods-alttext'); ?></p>
                </fieldset>
              </td>
            </tr>
          </table>

          <?php submit_button(__('Save Settings', 'wilderwoods-alttext')); ?>
        </form>
      </div>
<?php
    }
  }
}
