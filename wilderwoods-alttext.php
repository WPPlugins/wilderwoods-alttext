<?php

/**
 * Plugin Name:       WilderWoods AltText
 * Description:       Generate meaningful, SEO-friendly alt text in the background with intelligent queue processing, automatic retries, and an intuitive Media Library workflow.
 * Version:           1.0.4
 * Author:            WilderWoods Website Development
 * Author URI:        https://wilderwoodswebdev.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wilderwoods-alttext
 */

// SECURITY BARRICADE: Prevent direct access execution by malicious external scripts
if (! defined('ABSPATH')) {
  exit;
}

// CONSTANTS TRACKING MECHANISM: Simplifies file referencing hooks across directories
define('WP_AI_ALT_GEN_VERSION', '1.0.4');
define('WP_AI_ALT_GEN_PATH', plugin_dir_path(__FILE__));
define('WP_AI_ALT_GEN_URL', plugin_dir_url(__FILE__));
define('WP_AI_ALT_GEN_BASENAME', plugin_basename(__FILE__));

// =========================================================================
// FREEMIUS SDK INITIALIZATION
// =========================================================================
if (! function_exists('altcraft_fs')) {
  function altcraft_fs()
  {
    global $altcraft_fs;

    if (! isset($altcraft_fs)) {
      $freemius_start = WP_AI_ALT_GEN_PATH . 'vendor/freemius/start.php';

      if (file_exists($freemius_start)) {
        require_once $freemius_start;

        $altcraft_fs = fs_dynamic_init(array(
          'id'                  => '35375',
          'slug'                => 'wilderwoods-alttext',
          'type'                => 'plugin',
          'public_key'          => 'pk_679957e99dc06c37940fc223e89cb',
          'is_premium'          => false,
          'has_premium_version' => false,
          'has_addons'          => false,
          'has_paid_plans'      => true,
          'has_paid_plans_only' => false,
          'is_org_compliant'    => true,
          'is_anonymous'        => true,
          'menu'                => array(
            'slug'    => 'wilderwoods-alttext',
            'contact' => false,
            'support' => false,
            'parent'  => array(
              'slug' => 'options-general.php',
            ),
          ),
        ));
      }
    }

    return $altcraft_fs;
  }

  if (function_exists('altcraft_fs')) {
    altcraft_fs();
    altcraft_fs()->add_filter('show_account_tab', '__return_false');
    altcraft_fs()->add_filter('is_submenu_visible', '__return_false');
    do_action('altcraft_fs_loaded');
  }
}

/**
 * 1. BUNDLE & INITIALIZE ACTION SCHEDULER QUEUE LIBRARY
 *
 * Runs at priority 0 to beat early plugins loading at priority 1.
 */
function wp_ai_alt_gen_load_action_scheduler()
{
  if (! class_exists('ActionScheduler') && file_exists(WP_AI_ALT_GEN_PATH . 'vendor/action-scheduler/action-scheduler.php')) {
    require_once WP_AI_ALT_GEN_PATH . 'vendor/action-scheduler/action-scheduler.php';
  }
}
add_action('plugins_loaded', 'wp_ai_alt_gen_load_action_scheduler', 0);

/**
 * 2. PLUGIN LIFECYCLE MANAGEMENT HOOKS
 */
function wp_ai_alt_gen_activate()
{
  if (! get_option('wp_ai_alt_gen_settings')) {
    $defaults = array(
      'overwrite' => 'no',
    );
    update_option('wp_ai_alt_gen_settings', $defaults);
  }

  // Only generates and persists the local sync key here — no network call.
  // Registering with WilderWoods AltText Cloud is deferred to the first deliberate
  // action (first Generate click, or visiting Settings) via
  // WP_AI_Alt_Gen_Sync_Key::ensure_account_registered(), rather than
  // firing silently on activation. See that method's docblock for why.
  $sync_key_file = WP_AI_ALT_GEN_PATH . 'includes/class-sync-key.php';
  if (file_exists($sync_key_file)) {
    require_once $sync_key_file;
  }

  if (class_exists('WP_AI_Alt_Gen_Sync_Key')) {
    WP_AI_Alt_Gen_Sync_Key::get_key();
  }
}
register_activation_hook(__FILE__, 'wp_ai_alt_gen_activate');

function wp_ai_alt_gen_deactivate()
{
  // FIXED: Use the correct ACTION_HOOK name
  if (function_exists('as_unschedule_all_actions')) {
    as_unschedule_all_actions('wp_ai_alt_gen_process_async_image');
  }
  flush_rewrite_rules();
}
register_deactivation_hook(__FILE__, 'wp_ai_alt_gen_deactivate');

/**
 * 2b. PLUGIN LIST ROW ACTIONS
 */
function wp_ai_alt_gen_plugin_action_links($links)
{
  $clean = array(
    'settings' => '<a href="' . esc_url(admin_url('options-general.php?page=wilderwoods-alttext')) . '">' . esc_html__('Settings', 'wilderwoods-alttext') . '</a>',
  );

  if (isset($links['deactivate'])) {
    $clean['deactivate'] = $links['deactivate'];
  }

  return $clean;
}
add_filter('plugin_action_links_' . WP_AI_ALT_GEN_BASENAME, 'wp_ai_alt_gen_plugin_action_links', 999);

/**
 * 2c. FIRST-ACTIVATION CONSENT NOTICE
 *
 * Reinforces the readme's disclosure with an explicit, dismissible in-admin
 * notice the first time an admin sees the dashboard after activation. Not
 * strictly required, but strengthens the "explicit consent" posture the
 * WP.org guidelines ask for around external service connections, beyond
 * relying on the readme disclosure alone.
 */
function wp_ai_alt_gen_maybe_show_consent_notice()
{
  if (get_option('altcraft_consent_notice_dismissed')) {
    return;
  }

  if (! current_user_can('manage_options')) {
    return;
  }

  $screen = get_current_screen();

  // FIXED: Updated screen ID to match the new settings page slug
  $allowed_screens = array('dashboard', 'plugins', 'settings_page_wilderwoods-alttext');
  if (! $screen || ! in_array($screen->id, $allowed_screens, true)) {
    return;
  }
?>
  <div class="notice notice-info is-dismissible altcraft-consent-notice">
    <p>
      <strong><?php esc_html_e('WilderWoods AltText:', 'wilderwoods-alttext'); ?></strong>
      <?php
      // FIXED: Changed printf to echo. Removed the unused $settings_url variable 
      // and the trailing comma that was causing a PHP syntax error.
      echo esc_html__('WilderWoods AltText connects to WilderWoods AltText Cloud to generate AI metadata. To do this, it securely sends image URLs and basic site context to our servers. No account or API key is needed, and you start with 40 free credits.', 'wilderwoods-alttext');
      ?>
    </p>
  </div>
<?php
}
add_action('admin_notices', 'wp_ai_alt_gen_maybe_show_consent_notice');

function wp_ai_alt_gen_ajax_dismiss_consent_notice()
{
  check_ajax_referer('altcraft_dismiss_consent_notice', 'nonce');

  if (! current_user_can('manage_options')) {
    wp_send_json_error();
  }

  update_option('altcraft_consent_notice_dismissed', 1);
  wp_send_json_success();
}
add_action('wp_ajax_altcraft_dismiss_consent_notice', 'wp_ai_alt_gen_ajax_dismiss_consent_notice');

/**
 * 2d. ENQUEUE CONSENT NOTICE INLINE SCRIPT
 * 
 * Replaces the inline <script> tag to comply with WP.org CSP guidelines.
 * Uses wp_add_inline_script() attached to a dummy handle.
 */
function wp_ai_alt_gen_enqueue_consent_script()
{
  // Register a dummy script handle to attach the inline script to.
  wp_register_script('altcraft-consent-notice-js', false, array(), WP_AI_ALT_GEN_VERSION);
  wp_enqueue_script('altcraft-consent-notice-js');

  $inline_js = "
    document.addEventListener('click', function(e) {
      var notice = e.target.closest('.altcraft-consent-notice');
      if (!notice || !e.target.classList.contains('notice-dismiss')) {
        return;
      }
      var xhr = new XMLHttpRequest();
      xhr.open('POST', '" . esc_js(admin_url('admin-ajax.php')) . "', true);
      xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
      xhr.send('action=altcraft_dismiss_consent_notice&nonce=' + encodeURIComponent('" . esc_js(wp_create_nonce('altcraft_dismiss_consent_notice')) . "'));
    });
  ";
  wp_add_inline_script('altcraft-consent-notice-js', $inline_js);
}
add_action('admin_enqueue_scripts', 'wp_ai_alt_gen_enqueue_consent_script');

/**
 * 3. CORE SUBMODULE INITIALIZATION LOOP
 */
function wp_ai_alt_gen_init()
{
  $files = array(
    'includes/class-sync-key.php',
    'includes/class-gemini-adapter.php',
    'admin/class-context-builder.php',
    'admin/class-generator-worker.php',
    'admin/class-bulk-processor.php',
    'admin/class-single-image.php',
    'admin/class-admin-settings.php',
  );

  foreach ($files as $file) {
    $full_path = WP_AI_ALT_GEN_PATH . $file;
    if (file_exists($full_path)) {
      require_once $full_path;
    }
  }

  if (is_admin() && class_exists('WP_AI_Alt_Gen_Admin_Settings')) {
    new WP_AI_Alt_Gen_Admin_Settings();
  }
}
add_action('plugins_loaded', 'wp_ai_alt_gen_init', 10);
