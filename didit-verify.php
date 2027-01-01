<?php
/**
 * Plugin Name: Didit
 * Plugin URI:  https://github.com/didit-protocol/plugin-wordpress
 * Description: Identity verification for WordPress & WooCommerce using the Didit SDK.
 * Version:     0.4.3
 * Author:      Didit
 * Author URI:  https://didit.me
 * License:     GPL-2.0-or-later
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * Text Domain: didit-verify
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
  exit;
}

define('DIDIT_VERIFY_VERSION', '0.4.3');
define('DIDIT_VERIFY_URL', plugin_dir_url(__FILE__));
define('DIDIT_API_URL', 'https://verification.didit.me/v3/session/');

require_once __DIR__ . '/includes/class-didit-lock.php';
require_once __DIR__ . '/includes/class-didit-api.php';
require_once __DIR__ . '/includes/class-didit-workflows.php';
require_once __DIR__ . '/includes/class-didit-report.php';
require_once __DIR__ . '/includes/class-didit-placements.php';
require_once __DIR__ . '/includes/class-didit-actions.php';
require_once __DIR__ . '/includes/class-didit-sign-in.php';

final class Didit_Verify
{
  /** Seconds a decision request may take, plus the difference between Didit's servers. */
  const ANSWER_MARGIN = 20;
  const RECONCILE_HOOK = 'didit_reconcile_session';

  private $block_session_id = '';
  private $sdk_styles_enqueued = false;
  private $sdk_scripts_enqueued = false;

  public static function init()
  {
    static $instance = null;
    if (null === $instance) {
      $instance = new self();
    }
    return $instance;
  }

  private function __construct()
  {
    add_action('init', [$this, 'load_textdomain']);
    add_action(self::RECONCILE_HOOK, [$this, 'reconcile_session'], 10, 2);

    add_action('admin_menu', [$this, 'admin_menu']);
    add_action('admin_init', [$this, 'admin_register_settings']);
    add_action('admin_notices', [$this, 'configuration_notice']);
    add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);

    add_filter('manage_users_columns', [$this, 'users_column']);
    add_filter('manage_users_custom_column', [$this, 'users_column_content'], 10, 3);

    add_action('rest_api_init', [$this, 'register_routes']);

    add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
    add_shortcode('didit_verify', [$this, 'render_shortcode']);
    add_shortcode('didit_status', [$this, 'render_status_shortcode']);
    add_shortcode('didit_gate', [$this, 'render_gate_shortcode']);

    add_action('woocommerce_loaded', [$this, 'wc_hooks']);

    // Late, so the eraser can be put first in the list: see register_eraser().
    add_filter('wp_privacy_personal_data_erasers', [$this, 'register_eraser'], 99);
    add_action('show_user_profile', [$this, 'user_profile_report']);
    add_action('edit_user_profile', [$this, 'user_profile_report']);

    Didit_Verify_Workflows::hooks();
    Didit_Verify_Placements::init($this);
    Didit_Verify_Actions::init($this);
    Didit_Verify_Sign_In::init();
  }

  public function load_textdomain()
  {
    // Loads the German translations bundled in languages/; WordPress.org language packs still take precedence.
    load_plugin_textdomain('didit-verify', false, dirname(plugin_basename(__FILE__)) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
  }

  public function admin_menu()
  {
    add_options_page(
      __('Didit Verify', 'didit-verify'),
      __('Didit Verify', 'didit-verify'),
      'manage_options',
      'didit-verify',
      [$this, 'admin_render_page']
    );
  }

  public function configuration_notice()
  {
    if (!current_user_can('manage_options') || 'settings_page_didit-verify' !== get_current_screen()->id) {
      return;
    }
    if ('unilink' === get_option('didit_mode', 'unilink') || !get_option('didit_api_key')) {
      echo '<div class="notice notice-warning"><p>' . esc_html__(
        'UniLink opens a verification flow for manual review. To protect content or checkout, use API Session mode with a Workflow ID and API Key. Only a confirmed Didit decision grants access. Users verified by older plugin versions must verify again.',
        'didit-verify'
      ) . '</p></div>';
    }
  }

  public function admin_register_settings()
  {
    $fields = [
      'didit_mode' => ['sanitize_callback' => 'sanitize_text_field', 'default' => 'unilink'],
      'didit_unilink_url' => ['sanitize_callback' => 'esc_url_raw', 'default' => ''],
      'didit_workflow_id' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_api_key' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_vendor_data_mode' => ['sanitize_callback' => 'sanitize_text_field', 'default' => 'user_id'],
      'didit_vendor_data_prefix' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_callback_url' => ['sanitize_callback' => 'esc_url_raw', 'default' => ''],
      'didit_callback_method' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_language' => ['sanitize_callback' => 'sanitize_text_field', 'default' => 'auto'],
      'didit_require_login' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => true],
      'didit_display_mode' => ['sanitize_callback' => 'sanitize_text_field', 'default' => 'modal'],
      'didit_show_close_btn' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => true],
      'didit_exit_confirmation' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => true],
      'didit_close_on_complete' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_logging' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_wc_required' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_wc_mode' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_wc_scope' => ['sanitize_callback' => 'sanitize_text_field', 'default' => 'all'],
      'didit_wc_position' => ['sanitize_callback' => 'sanitize_text_field', 'default' => 'before_submit'],
      'didit_wc_send_billing' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => true],
      'didit_wc_hold' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_wc_reminders' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_wc_reminder_interval' => ['sanitize_callback' => 'absint', 'default' => 3],
      'didit_wc_reminder_max' => ['sanitize_callback' => 'absint', 'default' => 3],
      'didit_wc_title' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_wc_checkout_text' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_wc_post_purchase_text' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_webhook_secret' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_btn_text' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_btn_success_text' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_btn_bg_color' => ['sanitize_callback' => 'sanitize_hex_color', 'default' => '#111111'],
      'didit_btn_text_color' => ['sanitize_callback' => 'sanitize_hex_color', 'default' => '#ffffff'],
      'didit_btn_border_radius' => ['sanitize_callback' => 'absint', 'default' => 999],
      'didit_btn_padding_v' => ['sanitize_callback' => 'absint', 'default' => 12],
      'didit_btn_padding_h' => ['sanitize_callback' => 'absint', 'default' => 24],
      'didit_btn_font_size' => ['sanitize_callback' => 'absint', 'default' => 16],
      'didit_console_url' => ['sanitize_callback' => 'esc_url_raw', 'default' => ''],
      Didit_Verify_Workflows::OPTION => ['sanitize_callback' => [Didit_Verify_Workflows::class, 'sanitize_map'], 'default' => []],
      'didit_registration_enabled' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_gate_enabled' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_my_account_enabled' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_business_enabled' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_gate_categories' => ['sanitize_callback' => [Didit_Verify_Placements::class, 'sanitize_categories'], 'default' => []],
      'didit_aml_enabled' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_aml_threshold' => ['sanitize_callback' => [Didit_Verify_Actions::class, 'sanitize_amount'], 'default' => 0],
      'didit_aml_monitoring' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_aml_hold' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_contact_phone' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_contact_email' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_signin_enabled' => ['sanitize_callback' => 'rest_sanitize_boolean', 'default' => false],
      'didit_signin_publishable_key' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
      'didit_signin_application_id' => ['sanitize_callback' => 'sanitize_text_field', 'default' => ''],
    ];

    foreach ($fields as $name => $args) {
      register_setting('didit_verify', $name, $args);
    }

    add_settings_section('didit_connection', __('Connection', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_mode', __('Mode', 'didit-verify'), [$this, 'field_mode'], 'didit-verify', 'didit_connection');
    add_settings_field('didit_unilink_url', __('UniLink URL', 'didit-verify'), [$this, 'field_unilink'], 'didit-verify', 'didit_connection');
    add_settings_field('didit_workflow_id', __('Workflow ID', 'didit-verify'), [$this, 'field_workflow_id'], 'didit-verify', 'didit_connection');
    add_settings_field('didit_api_key', __('API Key', 'didit-verify'), [$this, 'field_api_key'], 'didit-verify', 'didit_connection');

    add_settings_section('didit_placements_section', __('Workflows and placements', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_workflows', __('Your workflows', 'didit-verify'), [Didit_Verify_Workflows::class, 'render_catalogue'], 'didit-verify', 'didit_placements_section');
    add_settings_field('didit_placements', __('Placements', 'didit-verify'), [Didit_Verify_Workflows::class, 'render_placements'], 'didit-verify', 'didit_placements_section');
    add_settings_field('didit_gate_categories', __('Age-restricted categories', 'didit-verify'), [Didit_Verify_Placements::class, 'field_gate_categories'], 'didit-verify', 'didit_placements_section');
    add_settings_field('didit_console_url', __('Console link', 'didit-verify'), [$this, 'field_console_url'], 'didit-verify', 'didit_placements_section');

    add_settings_section('didit_actions', __('Direct checks', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_aml_enabled', __('AML screening at checkout', 'didit-verify'), [Didit_Verify_Actions::class, 'field_aml'], 'didit-verify', 'didit_actions');
    add_settings_field('didit_contact_checks', __('Phone and email', 'didit-verify'), [Didit_Verify_Actions::class, 'field_contact'], 'didit-verify', 'didit_actions');

    add_settings_section('didit_signin', __('Sign in with Didit', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_signin_enabled', __('Sign-in', 'didit-verify'), [Didit_Verify_Sign_In::class, 'field_settings'], 'didit-verify', 'didit_signin');

    add_settings_section('didit_session', __('Session Options (API mode)', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_vendor_data_mode', __('Vendor Data', 'didit-verify'), [$this, 'field_vendor_data'], 'didit-verify', 'didit_session');
    add_settings_field('didit_callback_url', __('Callback URL', 'didit-verify'), [$this, 'field_callback_url'], 'didit-verify', 'didit_session');
    add_settings_field('didit_callback_method', __('Callback Method', 'didit-verify'), [$this, 'field_callback_method'], 'didit-verify', 'didit_session');
    add_settings_field('didit_language', __('Language', 'didit-verify'), [$this, 'field_language'], 'didit-verify', 'didit_session');

    add_settings_section('didit_sdk', __('Display Options', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_display_mode', __('Display Mode', 'didit-verify'), [$this, 'field_display_mode'], 'didit-verify', 'didit_sdk');
    add_settings_field('didit_show_close_btn', __('Close Button', 'didit-verify'), [$this, 'field_show_close_btn'], 'didit-verify', 'didit_sdk');
    add_settings_field('didit_exit_confirmation', __('Exit Confirmation', 'didit-verify'), [$this, 'field_exit_confirmation'], 'didit-verify', 'didit_sdk');
    add_settings_field('didit_close_on_complete', __('Auto-close', 'didit-verify'), [$this, 'field_close_on_complete'], 'didit-verify', 'didit_sdk');
    add_settings_field('didit_logging', __('Debug Logging', 'didit-verify'), [$this, 'field_logging'], 'didit-verify', 'didit_sdk');

    add_settings_section('didit_button', __('Button Appearance', 'didit-verify'), [$this, 'section_button_preview'], 'didit-verify');
    add_settings_field('didit_btn_text', __('Button Text', 'didit-verify'), [$this, 'field_btn_text'], 'didit-verify', 'didit_button');
    add_settings_field('didit_btn_success_text', __('Success Text', 'didit-verify'), [$this, 'field_btn_success_text'], 'didit-verify', 'didit_button');
    add_settings_field('didit_btn_bg_color', __('Background Color', 'didit-verify'), [$this, 'field_btn_bg_color'], 'didit-verify', 'didit_button');
    add_settings_field('didit_btn_text_color', __('Text Color', 'didit-verify'), [$this, 'field_btn_text_color'], 'didit-verify', 'didit_button');
    add_settings_field('didit_btn_border_radius', __('Border Radius', 'didit-verify'), [$this, 'field_btn_border_radius'], 'didit-verify', 'didit_button');
    add_settings_field('didit_btn_padding', __('Padding', 'didit-verify'), [$this, 'field_btn_padding'], 'didit-verify', 'didit_button');
    add_settings_field('didit_btn_font_size', __('Font Size', 'didit-verify'), [$this, 'field_btn_font_size'], 'didit-verify', 'didit_button');

    add_settings_section('didit_security', __('Security', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_require_login', __('Require Login', 'didit-verify'), [$this, 'field_require_login'], 'didit-verify', 'didit_security');
    add_settings_field('didit_webhook_secret', __('Webhook Secret', 'didit-verify'), [$this, 'field_webhook_secret'], 'didit-verify', 'didit_security');

    add_settings_section('didit_woocommerce', __('WooCommerce', 'didit-verify'), '__return_false', 'didit-verify');
    add_settings_field('didit_wc_mode', __('Verification Mode', 'didit-verify'), [$this, 'field_wc_mode'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_scope', __('Product Scope', 'didit-verify'), [$this, 'field_wc_scope'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_position', __('Position', 'didit-verify'), [$this, 'field_wc_position'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_title', __('Section Title', 'didit-verify'), [$this, 'field_wc_title'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_checkout_text', __('Checkout Message', 'didit-verify'), [$this, 'field_wc_checkout_text'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_post_purchase_text', __('Post-purchase Message', 'didit-verify'), [$this, 'field_wc_post_purchase_text'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_send_billing', __('Send Billing Data', 'didit-verify'), [$this, 'field_wc_send_billing'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_hold', __('Hold Orders', 'didit-verify'), [$this, 'field_wc_hold'], 'didit-verify', 'didit_woocommerce');
    add_settings_field('didit_wc_reminders', __('Reminders', 'didit-verify'), [$this, 'field_wc_reminders'], 'didit-verify', 'didit_woocommerce');
  }

  public function admin_enqueue_scripts($hook)
  {
    if (in_array($hook, ['settings_page_didit-verify', 'users.php', 'profile.php', 'user-edit.php', 'post.php', 'post-new.php', 'woocommerce_page_wc-orders'], true)) {
      wp_enqueue_style('didit-admin', DIDIT_VERIFY_URL . 'assets/css/didit-admin.css', [], DIDIT_VERIFY_VERSION);
    }
    if ('settings_page_didit-verify' !== $hook) {
      return;
    }
    wp_enqueue_script(
      'didit-admin',
      DIDIT_VERIFY_URL . 'assets/js/didit-admin.js',
      [],
      DIDIT_VERIFY_VERSION,
      true
    );
  }

  public function field_mode()
  {
    $v = get_option('didit_mode', 'unilink');
    printf(
      '<select name="didit_mode">
				<option value="unilink" %s>%s</option>
				<option value="api" %s>%s</option>
			</select>
			<p class="description">%s</p>',
      selected($v, 'unilink', false),
      esc_html__('UniLink — no backend needed', 'didit-verify'),
      selected($v, 'api', false),
      esc_html__('API Session — recommended for production', 'didit-verify'),
      esc_html__('UniLink uses a fixed URL. API mode creates a unique session per user (requires Workflow ID + API Key).', 'didit-verify')
    );
  }

  public function field_unilink()
  {
    printf(
      '<input type="url" name="didit_unilink_url" value="%s" class="regular-text" placeholder="https://verify.didit.me/u/..." />
			<p class="description">%s</p>',
      esc_attr(get_option('didit_unilink_url', '')),
      esc_html__('Get this from Didit Console → Your Workflow → Copy Link.', 'didit-verify')
    );
  }

  public function field_workflow_id()
  {
    printf(
      '<input type="text" name="didit_workflow_id" value="%s" class="regular-text" />
			<p class="description">%s</p>',
      esc_attr(get_option('didit_workflow_id', '')),
      esc_html__('Required for API mode. Found in Didit Console → Workflows.', 'didit-verify')
    );
  }

  public function field_api_key()
  {
    printf(
      '<input type="password" name="didit_api_key" value="%s" class="regular-text" autocomplete="off" />
			<p class="description">%s</p>',
      esc_attr(get_option('didit_api_key', '')),
      esc_html__('Found in Didit Console → API & Webhooks. Used by your WordPress server to create and confirm sessions. Keep it private.', 'didit-verify')
    );
  }

  public function field_console_url()
  {
    printf(
      '<input type="url" name="didit_console_url" value="%s" class="large-text" placeholder="https://business.didit.me/console/…" />
      <p class="description">%s</p>',
      esc_attr(get_option('didit_console_url', '')),
      esc_html__('Paste the address of any page of this application in the Didit Console. Orders and user profiles then link straight to each verification. Without it, the link opens the console home.', 'didit-verify')
    );
  }

  public function field_vendor_data()
  {
    $mode = get_option('didit_vendor_data_mode', 'user_id');
    $prefix = get_option('didit_vendor_data_prefix', '');
    printf(
      '<select name="didit_vendor_data_mode" id="didit_vendor_data_mode">
				<option value="user_id" %s>%s</option>
				<option value="user_email" %s>%s</option>
				<option value="custom" %s>%s</option>
				<option value="none" %s>%s</option>
			</select>
			<p class="description">%s</p>
			<div id="didit-vendor-prefix-row" style="margin-top:0.5rem;%s">
				<input type="text" name="didit_vendor_data_prefix" value="%s" class="regular-text" placeholder="mystore-" />
				<p class="description">%s</p>
			</div>',
      selected($mode, 'user_id', false),
      esc_html__('WordPress User ID (e.g. wp-42)', 'didit-verify'),
      selected($mode, 'user_email', false),
      esc_html__('User Email (e.g. john@example.com)', 'didit-verify'),
      selected($mode, 'custom', false),
      esc_html__('Custom prefix + User ID', 'didit-verify'),
      selected($mode, 'none', false),
      esc_html__('None — do not send vendor data', 'didit-verify'),
      esc_html__('Identifies each user in the Didit dashboard. Allows session tracking and aggregation across multiple verifications.', 'didit-verify'),
      'custom' === $mode ? '' : 'display:none;',
      esc_attr($prefix),
      esc_html__('Prefix prepended to the User ID (e.g. "mystore-" → "mystore-42"). Leave empty for just the ID.', 'didit-verify')
    );
  }

  public function field_callback_url()
  {
    printf(
      '<input type="url" name="didit_callback_url" value="%s" class="regular-text" placeholder="https://yoursite.com/verification-done" />
			<p class="description">%s</p>',
      esc_attr(get_option('didit_callback_url', '')),
      esc_html__('URL to redirect the user after verification completes. Didit appends verificationSessionId and status as query parameters. Leave empty to disable.', 'didit-verify')
    );
  }

  public function field_callback_method()
  {
    $v = get_option('didit_callback_method', '');
    printf(
      '<select name="didit_callback_method">
				<option value="" %s>%s</option>
				<option value="initiator" %s>%s</option>
				<option value="completer" %s>%s</option>
				<option value="both" %s>%s</option>
			</select>
			<p class="description">%s</p>',
      selected($v, '', false),
      esc_html__('— Default (initiator) —', 'didit-verify'),
      selected($v, 'initiator', false),
      esc_html__('Initiator — redirect the device that started the flow', 'didit-verify'),
      selected($v, 'completer', false),
      esc_html__('Completer — redirect the device that finishes the flow', 'didit-verify'),
      selected($v, 'both', false),
      esc_html__('Both — either device can trigger the callback', 'didit-verify'),
      esc_html__('Determines which device handles the redirect to the callback URL after verification.', 'didit-verify')
    );
  }

  public function field_language()
  {
    $v = get_option('didit_language', 'auto');
    $languages = [
      'auto' => 'Auto-detect (browser language)',
      'ar'   => 'العربية',
      'bg'   => 'Български',
      'bn'   => 'বাংলা',
      'bs'   => 'Bosanski',
      'ca'   => 'Català',
      'cnr'  => 'Crnogorski',
      'cs'   => 'Čeština',
      'da'   => 'Dansk',
      'de'   => 'Deutsch',
      'el'   => 'Ελληνικά',
      'en'   => 'English',
      'es'   => 'Español',
      'et'   => 'Eesti',
      'fa'   => 'فارسی',
      'fi'   => 'Suomi',
      'fr'   => 'Français',
      'he'   => 'עברית',
      'hi'   => 'हिन्दी',
      'hr'   => 'Hrvatski',
      'hu'   => 'Magyar',
      'hy'   => 'Հայերեն',
      'id'   => 'Bahasa Indonesia',
      'it'   => 'Italiano',
      'ja'   => '日本語',
      'ka'   => 'ქართული',
      'kk'   => 'Қазақша',
      'ko'   => '한국어',
      'ky'   => 'Кыргызча',
      'lt'   => 'Lietuvių',
      'lv'   => 'Latviešu',
      'mk'   => 'Македонски',
      'mn'   => 'Монгол',
      'ms'   => 'Bahasa Melayu',
      'nl'   => 'Nederlands',
      'no'   => 'Norsk',
      'pl'   => 'Polski',
      'pt'   => 'Português',
      'pt-BR'=> 'Português (Brasil)',
      'ro'   => 'Română',
      'ru'   => 'Русский',
      'sk'   => 'Slovenčina',
      'sl'   => 'Slovenščina',
      'so'   => 'Soomaali',
      'sq'   => 'Shqip',
      'sr'   => 'Српски',
      'sv'   => 'Svenska',
      'th'   => 'ไทย',
      'tr'   => 'Türkçe',
      'uk'   => 'Українська',
      'uz'   => 'Oʻzbekcha',
      'vi'   => 'Tiếng Việt',
      'zh'   => '中文',
      'zh-CN'=> '中文 (简体)',
      'zh-TW'=> '中文 (繁體)',
    ];

    echo '<select name="didit_language">';
    foreach ($languages as $code => $label) {
      printf('<option value="%s" %s>%s</option>', esc_attr($code), selected($v, $code, false), esc_html($label));
    }
    echo '</select>';
    printf('<p class="description">%s</p>', esc_html__('Language for the verification UI shown to the user. Auto-detect uses the browser language.', 'didit-verify'));
  }

  public function field_display_mode()
  {
    $v = get_option('didit_display_mode', 'modal');
    printf(
      '<select name="didit_display_mode">
        <option value="modal" %s>%s</option>
        <option value="embedded" %s>%s</option>
        <option value="redirect" %s>%s</option>
      </select>
      <p class="description">%s</p>
      <p class="description">%s</p>',
      selected($v, 'modal', false),
      esc_html__('Modal (popup) — opens over the page', 'didit-verify'),
      selected($v, 'embedded', false),
      esc_html__('Embedded (inline) — appears where the shortcode is placed', 'didit-verify'),
      selected($v, 'redirect', false),
      esc_html__('Redirect — opens the hosted verification page in the browser', 'didit-verify'),
      esc_html__('Modal opens a centered overlay. Embedded renders the verification directly on the page where you placed [didit_verify] or the WooCommerce checkout section.', 'didit-verify'),
      esc_html__('Choose Redirect when the camera cannot open inside a frame, for example the liveness step on Android Chrome. The shopper finishes on Didit\'s page and returns to the page where they started.', 'didit-verify')
    );
  }

  public function field_show_close_btn()
  {
    printf(
      '<label><input type="checkbox" name="didit_show_close_btn" value="1" %s /> %s</label>
      <p class="description">%s</p>',
      checked(get_option('didit_show_close_btn', true), true, false),
      esc_html__('Show close (X) button on the verification modal', 'didit-verify'),
      esc_html__('Uncheck to force users to complete verification (no way to close the modal). Useful for mandatory verification flows.', 'didit-verify')
    );
  }

  public function field_exit_confirmation()
  {
    printf(
      '<label><input type="checkbox" name="didit_exit_confirmation" value="1" %s /> %s</label>
      <p class="description">%s</p>',
      checked(get_option('didit_exit_confirmation', true), true, false),
      esc_html__('Show "Are you sure?" dialog when closing the modal', 'didit-verify'),
      esc_html__('Prevents accidental exits. Uncheck for a frictionless experience.', 'didit-verify')
    );
  }

  public function field_close_on_complete()
  {
    printf(
      '<label><input type="checkbox" name="didit_close_on_complete" value="1" %s /> %s</label>
      <p class="description">%s</p>',
      checked(get_option('didit_close_on_complete', false), true, false),
      esc_html__('Automatically close the modal when verification completes', 'didit-verify'),
      esc_html__('If unchecked, the modal stays open showing the result. Useful for WooCommerce checkout to return the user to the order flow quickly.', 'didit-verify')
    );
  }

  public function field_logging()
  {
    printf(
      '<label><input type="checkbox" name="didit_logging" value="1" %s /> %s</label>
      <p class="description">%s</p>',
      checked(get_option('didit_logging', false), true, false),
      esc_html__('Enable SDK debug logging in the browser console', 'didit-verify'),
      esc_html__('Logs all postMessage events and state changes. Only enable for troubleshooting.', 'didit-verify')
    );
  }

  public function section_button_preview()
  {
    $bg = get_option('didit_btn_bg_color', '#111111');
    $color = get_option('didit_btn_text_color', '#ffffff');
    $rad = (int) get_option('didit_btn_border_radius', 999);
    $pv = (int) get_option('didit_btn_padding_v', 12);
    $ph = (int) get_option('didit_btn_padding_h', 24);
    $fs = (int) get_option('didit_btn_font_size', 16);
    $text = $this->btn_text();
    ?>
    <div style="margin-bottom:1.5em;">
      <p class="description" style="margin-bottom:0.75em;">
        <?php esc_html_e('Live preview — changes update when you modify the fields below.', 'didit-verify'); ?>
      </p>
      <div style="padding:2rem; background:#f6f7f7; border:1px solid #ddd; border-radius:8px; text-align:center;">
        <button type="button" id="didit-btn-preview" style="background:<?php echo esc_attr($bg); ?>;
                 color:<?php echo esc_attr($color); ?>;
                 border:none;
                 border-radius:<?php echo esc_attr($rad); ?>px;
                 padding:<?php echo esc_attr($pv); ?>px <?php echo esc_attr($ph); ?>px;
                 font-size:<?php echo esc_attr($fs); ?>px;
                 font-weight:500;
                 font-family:inherit;
                 cursor:pointer;
                 line-height:1.4;">
          <?php echo esc_html($text); ?>
        </button>
      </div>
    </div>
    <?php
  }

  public function field_btn_text()
  {
    printf(
      '<input type="text" name="didit_btn_text" value="%s" class="regular-text" placeholder="%s" />
      <p class="description">%s</p>',
      esc_attr(get_option('didit_btn_text', '')),
      esc_attr__('Verify your Identity', 'didit-verify'),
      esc_html__('Label shown on the button before verification. Leave empty to use the default text, which follows the site language.', 'didit-verify')
    );
  }

  public function field_btn_success_text()
  {
    printf(
      '<input type="text" name="didit_btn_success_text" value="%s" class="regular-text" placeholder="%s" />
      <p class="description">%s</p>',
      esc_attr(get_option('didit_btn_success_text', '')),
      esc_attr__('Identity Verified ✓', 'didit-verify'),
      esc_html__('Label shown after successful verification. Leave empty to use the default text, which follows the site language.', 'didit-verify')
    );
  }

  public function field_btn_bg_color()
  {
    printf(
      '<input type="color" name="didit_btn_bg_color" value="%s" />
      <p class="description">%s</p>',
      esc_attr(get_option('didit_btn_bg_color', '#111111')),
      esc_html__('Button background color.', 'didit-verify')
    );
  }

  public function field_btn_text_color()
  {
    printf(
      '<input type="color" name="didit_btn_text_color" value="%s" />
      <p class="description">%s</p>',
      esc_attr(get_option('didit_btn_text_color', '#ffffff')),
      esc_html__('Button text color.', 'didit-verify')
    );
  }

  public function field_btn_border_radius()
  {
    printf(
      '<input type="number" name="didit_btn_border_radius" value="%s" min="0" max="999" style="width:80px" /> px
      <p class="description">%s</p>',
      esc_attr(get_option('didit_btn_border_radius', 999)),
      esc_html__('Corner rounding in pixels. 0 = square, 50 = pill shape.', 'didit-verify')
    );
  }

  public function field_btn_padding()
  {
    printf(
      '<input type="number" name="didit_btn_padding_v" value="%s" min="0" max="40" style="width:70px" /> px &nbsp;&times;&nbsp;
      <input type="number" name="didit_btn_padding_h" value="%s" min="0" max="60" style="width:70px" /> px
      <p class="description">%s</p>',
      esc_attr(get_option('didit_btn_padding_v', 12)),
      esc_attr(get_option('didit_btn_padding_h', 24)),
      esc_html__('Vertical × Horizontal padding in pixels.', 'didit-verify')
    );
  }

  public function field_btn_font_size()
  {
    printf(
      '<input type="number" name="didit_btn_font_size" value="%s" min="10" max="32" style="width:80px" /> px
      <p class="description">%s</p>',
      esc_attr(get_option('didit_btn_font_size', 16)),
      esc_html__('Button font size in pixels.', 'didit-verify')
    );
  }

  public function field_require_login()
  {
    printf(
      '<label><input type="checkbox" name="didit_require_login" value="1" %s /> %s</label>
			<p class="description">%s</p>',
      checked(get_option('didit_require_login', true), true, false),
      esc_html__('Only logged-in WordPress users can create verification sessions', 'didit-verify'),
      esc_html__('Strongly recommended. Prevents anonymous abuse. Uncheck only if you need guest checkout in WooCommerce.', 'didit-verify')
    );
  }

  public function field_wc_mode()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    $v = $this->wc_mode();
    printf(
      '<select name="didit_wc_mode">
        <option value="off" %s>%s</option>
        <option value="checkout" %s>%s</option>
        <option value="after_purchase" %s>%s</option>
      </select>
      <p class="description">%s</p>',
      selected($v, 'off', false),
      esc_html__('Off — no verification in WooCommerce', 'didit-verify'),
      selected($v, 'checkout', false),
      esc_html__('Require at checkout — order cannot be placed until verified', 'didit-verify'),
      selected($v, 'after_purchase', false),
      esc_html__('After purchase — low-barrier checkout, verify on the order confirmation page', 'didit-verify'),
      esc_html__('After-purchase mode shows the verification box on the order confirmation page, My Account order view, and order emails.', 'didit-verify')
    );
  }

  public function field_wc_scope()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    $v = $this->wc_scope();
    printf(
      '<select name="didit_wc_scope">
        <option value="all" %s>%s</option>
        <option value="include" %s>%s</option>
        <option value="exclude" %s>%s</option>
      </select>
      <p class="description">%s</p>',
      selected($v, 'all', false),
      esc_html__('All products — verification applies to every order', 'didit-verify'),
      selected($v, 'include', false),
      esc_html__('Only selected products — require verification only when the cart contains a selected product', 'didit-verify'),
      selected($v, 'exclude', false),
      esc_html__('All products except selected — skip verification only when every product in the cart is selected', 'didit-verify'),
      esc_html__('Select products on the product edit page: Product data → Advanced → "Didit verification". Mixed carts require verification whenever at least one product in the cart requires it.', 'didit-verify')
    );
  }

  public function field_wc_hold()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    printf(
      '<label><input type="checkbox" name="didit_wc_hold" value="1" %s /> %s</label>
			<p class="description">%s</p>',
      checked(get_option('didit_wc_hold', false), true, false),
      esc_html__('Hold orders (status "On hold") until identity verification is approved', 'didit-verify'),
      esc_html__('After-purchase mode only. Orders are released to "Processing" automatically when the Didit webhook reports approval — configure the Webhook Secret below for this to work.', 'didit-verify')
    );
  }

  public function field_wc_reminders()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    printf(
      '<label><input type="checkbox" name="didit_wc_reminders" value="1" %s /> %s</label>
			<p style="margin-top:0.5rem;">%s <input type="number" name="didit_wc_reminder_interval" value="%s" min="1" max="60" style="width:70px;" /> %s
			<input type="number" name="didit_wc_reminder_max" value="%s" min="1" max="20" style="width:70px;" /> %s</p>
			<p class="description">%s</p>',
      checked(get_option('didit_wc_reminders', false), true, false),
      esc_html__('Email customers who have not completed verification', 'didit-verify'),
      esc_html__('Every', 'didit-verify'),
      esc_attr(max(1, (int) get_option('didit_wc_reminder_interval', 3))),
      esc_html__('day(s), at most', 'didit-verify'),
      esc_attr(max(1, (int) get_option('didit_wc_reminder_max', 3))),
      esc_html__('reminder(s) per order.', 'didit-verify'),
      esc_html__('After-purchase mode only. Reminders stop as soon as the verification is approved or declined, or the order is cancelled.', 'didit-verify')
    );
  }

  public function field_webhook_secret()
  {
    printf(
      '<input type="password" name="didit_webhook_secret" value="%s" class="regular-text" autocomplete="off" />
			<p class="description">%s<br /><code>%s</code></p>',
      esc_attr(get_option('didit_webhook_secret', '')),
      esc_html__('Webhook secret from the Didit Business Console (API & Webhooks). Point the webhook destination to:', 'didit-verify'),
      esc_url(rest_url('didit/v1/webhook'))
    );
  }

  public function field_wc_position()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    $v = get_option('didit_wc_position', 'before_submit');
    printf(
      '<select name="didit_wc_position">
        <option value="before_checkout" %s>%s</option>
        <option value="after_billing" %s>%s</option>
        <option value="after_order_notes" %s>%s</option>
        <option value="before_submit" %s>%s</option>
      </select>
      <p class="description">%s</p>',
      selected($v, 'before_checkout', false),
      esc_html__('Top of checkout page — verify before filling the form', 'didit-verify'),
      selected($v, 'after_billing', false),
      esc_html__('After billing details — verify after entering name & address', 'didit-verify'),
      selected($v, 'after_order_notes', false),
      esc_html__('After order notes — verify after all customer fields', 'didit-verify'),
      selected($v, 'before_submit', false),
      esc_html__('Before "Place Order" (recommended) — last step before payment', 'didit-verify'),
      esc_html__('Where the verification section appears on the checkout page.', 'didit-verify')
    );
  }

  private function text_option(string $option, string $default): string
  {
    $value = trim((string) get_option($option, ''));
    return '' !== $value ? $value : $default;
  }

  private function btn_text(): string
  {
    return $this->text_option('didit_btn_text', __('Verify your Identity', 'didit-verify'));
  }

  private function btn_success_text(): string
  {
    return $this->text_option('didit_btn_success_text', __('Identity Verified ✓', 'didit-verify'));
  }

  private function wc_box_title(): string
  {
    return $this->text_option('didit_wc_title', __('Identity Verification', 'didit-verify'));
  }

  private function wc_checkout_text(): string
  {
    return $this->text_option('didit_wc_checkout_text', __('Please verify your identity before placing your order.', 'didit-verify'));
  }

  private function wc_post_purchase_text(): string
  {
    return $this->text_option('didit_wc_post_purchase_text', __('Please verify your identity to complete your order.', 'didit-verify'));
  }

  public function field_wc_title()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    printf(
      '<input type="text" name="didit_wc_title" value="%s" class="regular-text" placeholder="%s" />
			<p class="description">%s</p>',
      esc_attr(get_option('didit_wc_title', '')),
      esc_attr__('Identity Verification', 'didit-verify'),
      esc_html__('Heading of the verification section at checkout and after purchase. Leave empty to use the default text, which follows the site language.', 'didit-verify')
    );
  }

  public function field_wc_checkout_text()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    printf(
      '<input type="text" name="didit_wc_checkout_text" value="%s" class="large-text" placeholder="%s" />
			<p class="description">%s</p>',
      esc_attr(get_option('didit_wc_checkout_text', '')),
      esc_attr__('Please verify your identity before placing your order.', 'didit-verify'),
      esc_html__('Message shown in the verification section on the checkout page. Leave empty to use the default text, which follows the site language.', 'didit-verify')
    );
  }

  public function field_wc_post_purchase_text()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    printf(
      '<input type="text" name="didit_wc_post_purchase_text" value="%s" class="large-text" placeholder="%s" />
			<p class="description">%s</p>',
      esc_attr(get_option('didit_wc_post_purchase_text', '')),
      esc_attr__('Please verify your identity to complete your order.', 'didit-verify'),
      esc_html__('Message shown in the verification section after purchase (order confirmation page, My Account, emails). Leave empty to use the default text, which follows the site language.', 'didit-verify')
    );
  }

  public function field_wc_send_billing()
  {
    if (!class_exists('WooCommerce')) {
      echo '<p class="description">' . esc_html__('WooCommerce is not active.', 'didit-verify') . '</p>';
      return;
    }
    printf(
      '<label><input type="checkbox" name="didit_wc_send_billing" value="1" %s /> %s</label>
			<p class="description">%s</p>',
      checked(get_option('didit_wc_send_billing', true), true, false),
      esc_html__('Auto-send checkout billing data as expected_details & contact_details', 'didit-verify'),
      esc_html__('Sends name, email, phone, address, and country from the checkout form to Didit for pre-filling and cross-checking.', 'didit-verify')
    );
  }

  public function admin_render_page()
  {
    if (!current_user_can('manage_options')) {
      return;
    }
    ?>
    <div class="wrap didit-admin">
      <header class="didit-admin-header">
        <img class="didit-admin-logo" src="<?php echo esc_url(DIDIT_VERIFY_URL . 'assets/didit-wordmark.svg'); ?>" alt="Didit" width="104" height="36" />
        <div>
          <h1><?php esc_html_e('Identity verification', 'didit-verify'); ?></h1>
          <p><?php esc_html_e('Connect your workflow, customize verification, and manage customer access.', 'didit-verify'); ?></p>
        </div>
        <a class="button" href="https://docs.didit.me/integration/web-sdks/wordpress-woocommerce" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Documentation', 'didit-verify'); ?></a>
      </header>
      <hr class="wp-header-end" />
      <div class="didit-admin-results">
        <div><h2><?php esc_html_e('Verification results', 'didit-verify'); ?></h2>
        <p><?php esc_html_e('See customer status in Users and session decisions on WooCommerce orders. Open Didit Console for the full verification report.', 'didit-verify'); ?></p></div>
        <div class="didit-admin-actions">
          <?php if (current_user_can('list_users')) : ?><a class="button" href="<?php echo esc_url(admin_url('users.php')); ?>"><?php esc_html_e('View users', 'didit-verify'); ?></a><?php endif; ?>
          <a class="button" href="https://business.didit.me" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open Didit Console', 'didit-verify'); ?></a>
        </div>
      </div>
      <form method="post" action="options.php">
        <?php
        settings_fields('didit_verify');
        global $wp_settings_sections;
        foreach ($wp_settings_sections['didit-verify'] ?? [] as $section) {
          echo '<section class="didit-admin-card" aria-labelledby="' . esc_attr($section['id']) . '">';
          echo '<h2 id="' . esc_attr($section['id']) . '">' . esc_html($section['title']) . '</h2>';
          if ($section['callback']) {
            call_user_func($section['callback'], $section);
          }
          echo '<table class="form-table" role="presentation">';
          do_settings_fields('didit-verify', $section['id']);
          echo '</table></section>';
        }
        submit_button();
        ?>
      </form>
      <section class="didit-admin-card">
      <h3><?php esc_html_e('Shortcodes', 'didit-verify'); ?></h3>
      <code>[didit_verify]</code>
      <p class="description">
        <?php esc_html_e('Verification button styled with the settings above. Place on any page or post.', 'didit-verify'); ?>
      </p>
      <br />
      <code>[didit_verify text="Verify Now" success_text="Done!"]</code>
      <p class="description"><?php esc_html_e('Override the button text for a specific page.', 'didit-verify'); ?></p>

      <h3><?php esc_html_e('Status & Content Gating', 'didit-verify'); ?></h3>
      <code>[didit_status]</code>
      <p class="description">
        <?php esc_html_e('Shows "Identity Verified" or "Not Verified" for the logged-in user.', 'didit-verify'); ?></p>
      <br />
      <code>[didit_gate]Protected content here...[/didit_gate]</code>
      <p class="description">
        <?php esc_html_e('Content inside is only visible to verified users. Others see a verification prompt.', 'didit-verify'); ?>
      </p>
      </section>
    </div>
    <?php
  }

  public function register_routes()
  {
    register_rest_route('didit/v1', '/session', [
      'methods' => 'POST',
      'callback' => [$this, 'rest_create_session'],
      'permission_callback' => [$this, 'rest_check_permission'],
    ]);

    register_rest_route('didit/v1', '/verify', [
      'methods' => 'POST',
      'callback' => [$this, 'rest_save_verification'],
      'permission_callback' => [$this, 'rest_check_verify_permission'],
    ]);

    register_rest_route('didit/v1', '/webhook', [
      'methods' => 'POST',
      'callback' => [$this, 'rest_webhook'],
      'permission_callback' => '__return_true',
    ]);
  }

  public function rest_check_permission($request)
  {
    return $this->check_permission($request, $request->get_json_params());
  }

  /**
   * The nonce, order and login checks shared by both endpoints. $placement_input decides
   * the guest exception: the request itself when a session is created, the stored
   * session record when one is confirmed.
   */
  private function check_permission($request, $placement_input)
  {
    $nonce = $request->get_header('x_wp_nonce');
    if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
      return new WP_Error('rest_forbidden', __('Invalid security token.', 'didit-verify'), ['status' => 403]);
    }

    if ($this->validate_order_context($request->get_json_params()) || $this->pay_page_order($request->get_json_params())) {
      return true;
    }

    // Guest checkout is allowed only for the checkout verification itself: a cart that
    // needs checking says nothing about the visitor's other placements.
    $placement = is_array($placement_input) && is_string($placement_input['placement'] ?? null) ? $placement_input['placement'] : '';
    if (get_option('didit_require_login', true) && !is_user_logged_in()
      && !('checkout' === $placement && 'checkout' === $this->wc_mode() && $this->wc_cart_requires_verification())
      && !Didit_Verify_Placements::guest_may_start($placement_input)) {
      return new WP_Error('rest_forbidden', __('You must be logged in to start verification.', 'didit-verify'), ['status' => 401]);
    }

    return true;
  }

  /**
   * Confirming a result names only the session. A visitor without an account may
   * confirm a session this browser started for a placement open to guests, judged only
   * by the placement stored with the session: a placement named in the request is ignored.
   */
  public function rest_check_verify_permission($request)
  {
    $input = $request->get_json_params();
    $session_id = is_array($input) && is_string($input['sessionId'] ?? null) ? $input['sessionId'] : '';
    $record = $this->valid_session_id($session_id) ? $this->stored_session($session_id) : null;
    $placement = $this->session_belongs_to_request($record) ? (string) ($record['placement'] ?? '') : '';
    return $this->check_permission($request, ['placement' => $placement]);
  }

  private function validate_order_context($input)
  {
    if (!is_array($input) || !class_exists('WooCommerce') || 'after_purchase' !== $this->wc_mode()) {
      return null;
    }
    $order_id = absint($input['order_id'] ?? 0);
    $order_key = sanitize_text_field($input['order_key'] ?? '');
    if (!$order_id || !$order_key) {
      return null;
    }
    $order = wc_get_order($order_id);
    if (!$order || !hash_equals($order->get_order_key(), $order_key)) {
      return null;
    }
    return $order;
  }

  /**
   * The draft order whose order-pay page sent the request, while it waits for verification.
   * The session itself stays a checkout session of this browser: paying records it on the order.
   */
  private function pay_page_order($input)
  {
    if (!is_array($input) || !class_exists('WooCommerce') || 'checkout' !== $this->wc_mode()) {
      return null;
    }
    $order_id = absint($input['order_id'] ?? 0);
    $order_key = sanitize_text_field($input['order_key'] ?? '');
    $order = $order_id && '' !== $order_key ? wc_get_order($order_id) : null;
    return $order && hash_equals($order->get_order_key(), $order_key) && $this->can_verify_to_pay($order) ? $order : null;
  }

  /** Whether verifying lets this visitor pay the order on the order-pay page. */
  private function can_verify_to_pay($order): bool
  {
    // WooCommerce takes no payment for draft orders on that page since 11.3.1.
    return $order->has_status('checkout-draft')
      && (!defined('WC_VERSION') || version_compare(WC_VERSION, '11.3.1', '<'))
      && current_user_can('pay_for_order', $order->get_id())
      && $this->wc_block_requires_verification($order);
  }

  /**
   * The placement a session request is for. The browser names a placement, never a
   * workflow; unknown or switched-off placements are refused.
   *
   * @return string|WP_Error
   */
  private function request_placement($input, $order = null)
  {
    if ($order) {
      return 'checkout';
    }
    $placement = is_array($input) && isset($input['placement']) && is_string($input['placement']) ? $input['placement'] : 'default';
    if (!Didit_Verify_Workflows::is_placement($placement)) {
      return new WP_Error('didit_unknown_placement', __('This verification is not available.', 'didit-verify'), ['status' => 400]);
    }
    if (!Didit_Verify_Workflows::is_enabled($placement)) {
      return new WP_Error('didit_placement_disabled', __('This verification is not available.', 'didit-verify'), ['status' => 403]);
    }
    if (in_array($placement, ['my_account', 'business'], true) && !is_user_logged_in()) {
      return new WP_Error('rest_forbidden', __('You must be logged in to start verification.', 'didit-verify'), ['status' => 401]);
    }
    return $placement;
  }

  /**
   * The workflow a stored session ran, or '' when it is not known. Sessions created
   * before 0.4.0 did not record it, and the current default Workflow ID says nothing
   * about which workflow they passed: see session_workflow().
   */
  public function record_workflow($record): string
  {
    return is_array($record) && !empty($record['workflow_id']) ? (string) $record['workflow_id'] : '';
  }

  /**
   * The workflow of a session, recovered from Didit's decision for a session created
   * before 0.4.0 and remembered on the record. When Didit cannot say, the session
   * counts for no workflow and the person verifies again.
   */
  public function session_workflow(string $session_id, $record): string
  {
    $workflow_id = $this->record_workflow($record);
    if ('' !== $workflow_id || !is_array($record)) {
      return $workflow_id;
    }
    // Look up only approvals, and at most once an hour per session.
    if ('Approved' !== $this->normalize_status($record['status'] ?? '') || (int) ($record['workflow_lookup_at'] ?? 0) > time() - HOUR_IN_SECONDS) {
      return '';
    }
    // Record what Didit decides now, status and subject kind included, before the
    // migrated session is judged: an approval Didit has since declined grants nothing.
    $record['workflow_lookup_at'] = time();
    $read = $this->read_and_record($session_id, $record);
    if (is_wp_error($read) && 'didit_confirmation_busy' !== $read->get_error_code()) {
      // Only the lookup time is written, on the record as stored now: a status that
      // arrived during the read stays.
      Didit_Verify_Lock::with($this->session_lock($session_id), function () use ($session_id, $record) {
        $stored = $this->fresh_session($session_id);
        if (is_array($stored)) {
          $stored['workflow_lookup_at'] = $record['workflow_lookup_at'];
          $this->store_session($session_id, $stored);
        }
      });
    }
    return $this->record_workflow($this->stored_session($session_id));
  }

  /**
   * Copy what the confirmed decision says about the session itself onto its record:
   * the workflow it ran (sessions before 0.4.0 did not record it) and whether it
   * verified a person or a business.
   */
  public function with_decision_facts(array $record, array $decision): array
  {
    $workflow_id = isset($decision['workflow_id']) && is_string($decision['workflow_id']) ? sanitize_text_field($decision['workflow_id']) : '';
    if (empty($record['workflow_id']) && '' !== $workflow_id) {
      $record['workflow_id'] = $workflow_id;
    }
    $kind = isset($decision['session_kind']) && is_string($decision['session_kind']) ? strtolower($decision['session_kind']) : '';
    if (in_array($kind, ['user', 'business'], true)) {
      $record['session_kind'] = $kind;
    }
    return $record;
  }

  /**
   * Whether the session verified the kind of subject a placement is for: a company for
   * business customers, a person everywhere else. $placement is the placement that uses
   * the approval (by default the one that started the session), so a company approval
   * never satisfies a personal check that shares its workflow, nor the reverse.
   *
   * Only the kind Didit confirmed in a decision grants anything. With $confirmed false,
   * an open session not decided yet is judged by the workflow's type in the catalogue,
   * which is enough to show its progress but never to grant access.
   */
  public function record_kind_matches($record, string $placement = '', bool $confirmed = true): bool
  {
    if (!is_array($record)) {
      return false;
    }
    $placement = '' !== $placement ? $placement : (string) ($record['placement'] ?? '');
    $expected = 'business' === $placement ? 'business' : 'user';
    $kind = (string) ($record['session_kind'] ?? '');
    if ('' === $kind) {
      if ($confirmed) {
        return false;
      }
      $type = Didit_Verify_Workflows::type_of($this->record_workflow($record));
      $kind = '' === $type ? $expected : ('kyb' === $type ? 'business' : 'user');
    }
    return $kind === $expected;
  }

  /** What a Didit status grants for a placement: an approval of the wrong kind of subject declines. */
  public function grant_status($record, string $status, string $placement = ''): string
  {
    return 'Approved' === $status && !$this->record_kind_matches($record, $placement) ? 'Declined' : $status;
  }

  public function rest_create_session($request)
  {
    $input = $request->get_json_params();
    $order = $this->validate_order_context($input);
    $placement = $this->request_placement($input, $order);
    if (is_wp_error($placement)) {
      return $placement;
    }
    $workflow_id = Didit_Verify_Workflows::workflow_for($placement);

    // Approved since the order-pay page was shown: nothing to verify again.
    $pay_order = 'checkout' === $placement && !$order ? $this->pay_page_order($input) : null;
    $approved = $pay_order ? $this->approved_checkout_session('', $pay_order) : '';
    if ('' !== $approved) {
      return rest_ensure_response(['sessionId' => $approved, 'status' => 'Approved']);
    }

    // Continuing the session this browser or order already has costs nothing, so a retry
    // must not spend the visitor's creation budget or leave a duplicate session behind.
    $resume = $this->resumable_session($order, $workflow_id, $placement);
    if ($resume) {
      return is_wp_error($resume) ? $resume : rest_ensure_response($resume);
    }

    $rate_error = $this->check_rate_limit();
    if (is_wp_error($rate_error)) {
      return $rate_error;
    }

    $api_key = get_option('didit_api_key');

    if (empty($workflow_id) || empty($api_key)) {
      return new WP_Error('not_configured', __('Didit API credentials are not configured.', 'didit-verify'), ['status' => 500]);
    }

    // Bind approval to this browser before creating a session. Never bind a caller-supplied ID.
    $owner = $this->verification_owner(true);
    $body = ['workflow_id' => $workflow_id];

    $vendor_data = $this->resolve_vendor_data($owner);
    $callback_url = get_option('didit_callback_url', '');
    $callback_method = get_option('didit_callback_method', '');

    if ($vendor_data) {
      $body['vendor_data'] = $vendor_data;
    }
    // A redirected shopper comes back to the page they left, where the plugin can pick up the result.
    $return_url = $this->same_site_url($input['return_url'] ?? '');
    if ($return_url) {
      $callback_url = $return_url;
    }
    if ($callback_url) {
      $body['callback'] = $callback_url;
    }
    if ($callback_method) {
      $body['callback_method'] = $callback_method;
    }

    $language = get_option('didit_language', 'auto');
    if ($language && 'auto' !== $language) {
      $body['language'] = $language;
    }

    if (!empty($input['contact_details']) && is_array($input['contact_details'])) {
      $body['contact_details'] = $this->sanitize_contact_details($input['contact_details']);
    }

    if (!empty($input['expected_details']) && is_array($input['expected_details'])) {
      $body['expected_details'] = $this->sanitize_expected_details($input['expected_details']);
    }

    $billing = $order ?: $pay_order;
    if ($billing && get_option('didit_wc_send_billing', true)) {
      $contact = array_filter([
        'email' => sanitize_email($billing->get_billing_email()),
        'phone' => sanitize_text_field($billing->get_billing_phone()),
      ]);
      $address = implode(', ', array_filter([
        $billing->get_billing_address_1(),
        $billing->get_billing_address_2(),
        $billing->get_billing_city(),
        $billing->get_billing_state(),
        $billing->get_billing_postcode(),
      ]));
      $expected = array_filter([
        'first_name' => sanitize_text_field($billing->get_billing_first_name()),
        'last_name' => sanitize_text_field($billing->get_billing_last_name()),
        'country' => sanitize_text_field($billing->get_billing_country()),
        'address' => sanitize_text_field($address),
      ]);
      if ($contact) {
        $body['contact_details'] = $this->sanitize_contact_details($contact);
      }
      if ($expected) {
        $body['expected_details'] = $this->sanitize_expected_details($expected);
      }
    }

    if ($order && !is_user_logged_in()) {
      $body['vendor_data'] = 'order-' . $order->get_id();
    }

    if (!empty($input['portrait_image']) && is_string($input['portrait_image'])) {
      if (preg_match('/^[A-Za-z0-9+\/=]+$/', $input['portrait_image']) && strlen($input['portrait_image']) <= 2 * 1024 * 1024) {
        $body['portrait_image'] = $input['portrait_image'];
      }
    }

    $meta = [];
    if (is_user_logged_in()) {
      $user = wp_get_current_user();
      $meta['wp_user_id'] = $user->ID;
      $meta['wp_email'] = $user->user_email;
    }
    if ($order) {
      $meta['wc_order_id'] = $order->get_id();
    }
    $meta['wp_ip'] = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));

    if (!empty($input['metadata']) && is_string($input['metadata'])) {
      $extra = json_decode($input['metadata'], true);
      if (is_array($extra)) {
        $meta = array_merge($extra, $meta);
      }
    }
    $body['metadata'] = wp_json_encode($meta);

    $response = wp_remote_post(DIDIT_API_URL, [
      'headers' => [
        'Content-Type' => 'application/json',
        'x-api-key' => $api_key,
      ],
      'body' => wp_json_encode($body),
      'timeout' => 30,
    ]);

    if (is_wp_error($response)) {
      return new WP_Error('api_error', $response->get_error_message(), ['status' => 502]);
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response), true);

    if ($status_code < 200 || $status_code >= 300) {
      $raw = wp_remote_retrieve_body($response);
      if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log('Didit API error (' . $status_code . '): ' . $raw); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
      }
      $msg = $data['detail'] ?? $data['error'] ?? __('Didit API error', 'didit-verify');
      return new WP_Error('api_error', $msg, ['status' => $status_code]);
    }

    $url = $data['url'] ?? (isset($data['session_token'])
      ? 'https://verify.didit.me/session/' . $data['session_token']
      : null);

    $session_id = sanitize_text_field($data['session_id'] ?? '');
    if (!$url || !$this->valid_session_id($session_id)) {
      return new WP_Error('api_error', __('No verification URL returned.', 'didit-verify'), ['status' => 500]);
    }

    $user_id = get_current_user_id();
    if ($order && (int) $order->get_customer_id() !== $user_id) {
      $user_id = 0;
    }
    $this->store_session($session_id, [
      'owner' => $owner,
      'user_id' => $user_id,
      'order_id' => $order ? $order->get_id() : 0,
      'status' => 'Not Started',
      'event_timestamp' => 0,
      'revision' => $this->new_revision(),
      'consumed_order_id' => 0,
      'url' => esc_url_raw($url),
      'placement' => $placement,
      'workflow_id' => $workflow_id,
    ]);
    update_option($this->resume_key($owner), $session_id, false);
    if ('registration' === $placement) {
      // Kept apart from the resume pointer, which a later checkout session replaces, so
      // an account created at checkout can still find this browser's registration check.
      update_option($this->registration_key($owner), $session_id, false);
    }
    if ('checkout' === $placement && !$order) {
      // Likewise for checkout: a registration check started after it (a second hosted
      // redirect) reloads the checkout page, whose fields then start empty.
      update_option($this->checkout_key($owner), $session_id, false);
    }
    if ($user_id) {
      // A business check never stands in for the person's own identity check.
      update_user_meta($user_id, 'business' === $placement ? '_didit_kyb_pending_session_id' : '_didit_pending_session_id', $session_id);
      // The account's latest session per placement, so "Continue verification" reopens
      // the session waiting for this customer even after they started another check.
      $by_placement = get_user_meta($user_id, '_didit_placement_sessions', true);
      $by_placement = is_array($by_placement) ? $by_placement : [];
      $by_placement[$placement] = $session_id;
      update_user_meta($user_id, '_didit_placement_sessions', $by_placement);
    }

    if ($order) {
      $order->update_meta_data('_didit_session_id', sanitize_text_field($data['session_id'] ?? ''));
      $order->update_meta_data('_didit_session_url', esc_url_raw($url));
      if (!$this->confirmed_order_status($order)) {
        $order->update_meta_data('_didit_status', 'Not Started');
      }
      Didit_Verify_Actions::add_result_note($order, sprintf(
        /* translators: %s: Didit session id. */
        __('Didit: verification session created (%s).', 'didit-verify'),
        sanitize_text_field($data['session_id'] ?? '')
      ));
      $order->save();
    }

    do_action('didit_session_created', $url, get_current_user_id() ?: null, $vendor_data);

    return rest_ensure_response(['url' => $url, 'sessionId' => $session_id]);
  }

  private function same_site_url($url): string
  {
    if (!is_string($url) || '' === $url) {
      return '';
    }
    $url = esc_url_raw($url);
    $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    $site_host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    if (!in_array($scheme, ['http', 'https'], true) || '' === $host || $host !== $site_host) {
      return '';
    }
    return $url;
  }

  public function valid_session_id($session_id): bool
  {
    return is_string($session_id) && 1 === preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i', $session_id);
  }

  public function session_key($session_id): string
  {
    return 'didit_bound_' . hash('sha256', $session_id);
  }

  public function stored_session($session_id)
  {
    return $this->valid_session_id($session_id) ? get_option($this->session_key($session_id), false) : false;
  }

  public function store_session($session_id, array $record)
  {
    // The ID itself is kept so the personal-data eraser can delete the session at Didit.
    $record['session_id'] = (string) $session_id;
    update_option($this->session_key($session_id), $record, false);
  }

  /** The record as stored now, past any copy this request cached before taking the lock. */
  private function fresh_session($session_id)
  {
    return $this->valid_session_id($session_id) ? Didit_Verify_Lock::read_fresh_option($this->session_key($session_id)) : false;
  }

  /** Marks one stored state of a session. Never reused, unlike a count that can start again. */
  private function new_revision(): string
  {
    return bin2hex(random_bytes(8));
  }

  /** The per-session lock that serializes confirmations, webhooks and erasure. */
  public function session_lock($session_id): string
  {
    return $this->session_lock_for_hash(hash('sha256', (string) $session_id));
  }

  private function session_lock_for_hash(string $session_hash): string
  {
    return 'didit_session_lock_' . substr($session_hash, 0, 32);
  }

  public function resume_key(string $owner): string
  {
    return 'didit_resume_' . $owner;
  }

  public function registration_key(string $owner): string
  {
    return 'didit_registration_' . $owner;
  }

  public function checkout_key(string $owner): string
  {
    return 'didit_checkout_' . $owner;
  }

  /** The checkout session this browser started last, if any. */
  public function visitor_checkout_session(): string
  {
    $owner = $this->verification_owner();
    return '' === $owner ? '' : (string) get_option($this->checkout_key($owner), '');
  }

  /** The checkout session validated for the order being placed in this request. */
  private $checkout_session = '';

  /**
   * The approved checkout session for an order being placed: the one the checkout
   * posted, else the one this browser started last (the checkout's field and block data
   * are empty after a second hosted redirect reloaded the page). '' when neither is.
   * With $order, a session an unfinished attempt already gave to that order counts too.
   */
  private function approved_checkout_session($posted, $order = null): string
  {
    $posted = is_string($posted) ? sanitize_text_field($posted) : '';
    foreach (array_unique(array_filter([$posted, $this->visitor_checkout_session()])) as $session_id) {
      if ($this->checkout_session_is_approved($session_id, $order)) {
        return $session_id;
      }
    }
    return '';
  }

  /**
   * The checkout session to attach when no validation ran in this request: the posted
   * one if it belongs to this browser, else this browser's last checkout session.
   * attach_checkout_session() attaches it only if it is approved and unused.
   */
  private function checkout_session_for_request(string $posted): string
  {
    $posted = sanitize_text_field($posted);
    if ('' !== $posted && $this->valid_session_id($posted) && $this->session_belongs_to_request($this->stored_session($posted))) {
      return $posted;
    }
    return $this->visitor_checkout_session();
  }

  /**
   * This browser's checkout session when its stored decision already approves it for
   * the checkout workflow, so a reloaded checkout shows it as done. Reads only what is
   * stored; placing the order still confirms it with Didit.
   */
  public function visitor_checkout_approval($order = null): string
  {
    $session_id = $this->visitor_checkout_session();
    $record = '' !== $session_id ? $this->stored_session($session_id) : false;
    $workflow_id = Didit_Verify_Workflows::workflow_for('checkout');
    if (!is_array($record) || '' === $workflow_id || !$this->session_is_free($record, $order)
      || $this->record_workflow($record) !== $workflow_id
      || 'checkout' !== (string) ($record['placement'] ?? '')
      || 'Approved' !== $this->grant_status($record, $this->normalize_status($record['status'] ?? ''), 'checkout')) {
      return '';
    }
    return $session_id;
  }

  /** The registration session this browser started last, if any. */
  public function visitor_registration_session(): string
  {
    $owner = $this->verification_owner();
    return '' === $owner ? '' : (string) get_option($this->registration_key($owner), '');
  }

  private function status_is_open(string $status): bool
  {
    return in_array($this->normalize_status($status), ['Not Started', 'In Progress', 'Awaiting User', 'In Review', 'Resubmitted'], true);
  }

  /**
   * The session this visitor can continue, if any. A retry returns it instead of
   * creating another session, which is what kept Android shoppers locked out.
   */
  private function resumable_session($order = null, string $workflow_id = '', string $placement = '')
  {
    $candidates = [];
    $owner = $this->verification_owner();
    if ('' !== $owner) {
      $candidates[] = (string) get_option($this->resume_key($owner), '');
    }
    if ($order) {
      $candidates[] = (string) $order->get_meta('_didit_session_id');
    } elseif ('' !== $placement && is_user_logged_in()) {
      $by_placement = get_user_meta(get_current_user_id(), '_didit_placement_sessions', true);
      $candidates[] = is_array($by_placement) ? (string) ($by_placement[$placement] ?? '') : '';
    }

    foreach (array_unique(array_filter($candidates)) as $session_id) {
      $record = $this->stored_session($session_id);
      if (!is_array($record) || !$this->status_is_open((string) ($record['status'] ?? ''))) {
        continue;
      }
      if (!$this->session_belongs_to_request($record, $order)) {
        continue;
      }
      // A session of another workflow cannot finish this placement's check, and one
      // started for another placement would be refused by it even after approval.
      if ('' !== $workflow_id && $this->record_workflow($record) !== $workflow_id) {
        continue;
      }
      if ('' !== $placement && (string) ($record['placement'] ?? '') !== $placement) {
        continue;
      }
      // A guest session carries no account, so after logging in the visitor needs one that does.
      if (!$order && (int) $record['user_id'] !== get_current_user_id()) {
        continue;
      }
      $url = (string) ($record['url'] ?? '');
      if ('' === $url && $order) {
        $url = (string) $order->get_meta('_didit_session_url');
      }
      if ('' === $url) {
        continue;
      }
      // The stored status only moves when a webhook arrives, so ask Didit before reopening:
      // an abandoned or expired session would otherwise be handed back on every retry.
      $decision = $this->read_and_record($session_id, $record, 0, true);
      if (is_wp_error($decision) && 'didit_confirmation_busy' === $decision->get_error_code()) {
        // It kept changing while it was read: the shopper tries again, no second session.
        return $decision;
      }
      if (is_wp_error($decision) || !$this->status_is_open($decision['status'])) {
        continue;
      }
      return ['url' => $url, 'sessionId' => $session_id];
    }

    return null;
  }

  public function verification_owner(bool $create = false): string
  {
    $cookie = isset($_COOKIE['didit_verification_owner']) ? sanitize_text_field(wp_unslash($_COOKIE['didit_verification_owner'])) : '';
    if (!is_string($cookie) || !preg_match('/^[a-f0-9]{64}$/', $cookie)) {
      if (!$create) {
        return '';
      }
      $cookie = bin2hex(random_bytes(32));
      setcookie('didit_verification_owner', $cookie, [
        'expires' => time() + 30 * DAY_IN_SECONDS,
        'path' => '/',
        'secure' => is_ssl(),
        'httponly' => true,
        'samesite' => 'Lax',
      ]);
      $_COOKIE['didit_verification_owner'] = $cookie;
    }
    return hash('sha256', $cookie);
  }

  public function session_belongs_to_request($record, $order = null): bool
  {
    if (!is_array($record)) {
      return false;
    }
    if ($order) {
      return (int) $record['order_id'] === (int) $order->get_id();
    }
    return empty($record['order_id'])
      && (0 === (int) $record['user_id'] || (int) $record['user_id'] === get_current_user_id())
      && hash_equals($record['owner'], $this->verification_owner());
  }

  /**
   * Whether this visitor's session can still be used for an order: it was not used yet, or
   * it was given to this same $order by an attempt that ended before the order was saved.
   */
  private function session_is_free($record, $order = null): bool
  {
    if ($this->session_given_to($record, $order)) {
      $record['order_id'] = $record['consumed_order_id'] = 0;
    }
    return $this->session_belongs_to_request($record) && empty($record['consumed_order_id']);
  }

  private function session_given_to($record, $order): bool
  {
    return is_array($record) && $order && $order->get_id()
      && (int) ($record['order_id'] ?? 0) === (int) $order->get_id()
      && (int) ($record['consumed_order_id'] ?? 0) === (int) $order->get_id();
  }

  public function normalize_status($status): string
  {
    if (!is_string($status)) {
      return '';
    }
    foreach (['Not Started', 'In Progress', 'Awaiting User', 'In Review', 'Resubmitted', 'Approved', 'Declined', 'Abandoned', 'Expired', 'KYC Expired'] as $known) {
      if (strtolower(str_replace('_', ' ', $status)) === strtolower($known)) {
        return $known;
      }
    }
    return '';
  }

  public function confirm_session($session_id, $order = null)
  {
    $record = $this->stored_session($session_id);
    if (!$this->session_belongs_to_request($record, $order)) {
      return new WP_Error('didit_session_mismatch', __('Start a new verification from this page.', 'didit-verify'), ['status' => 403]);
    }
    $decision = $this->read_and_record($session_id, $record);
    if (is_wp_error($decision)) {
      return $decision;
    }
    // What the session grants for its own placement, never the raw status: a company
    // approval of a registration workflow creates no account.
    return $this->grant_status($this->stored_session($session_id), $decision['status']);
  }

  /**
   * The status Didit currently holds for a session, read from the decision endpoint.
   */
  private function fetch_decision_status($session_id)
  {
    $decision = $this->fetch_decision($session_id);
    return is_wp_error($decision) ? $decision : $decision['status'];
  }

  /**
   * The decision Didit currently holds for a session, with `status` normalized.
   *
   * @return array|WP_Error
   */
  public function fetch_decision($session_id)
  {
    $api_key = get_option('didit_api_key', '');
    if (!$api_key) {
      return new WP_Error('didit_not_configured', __('API Session mode is required to confirm verification.', 'didit-verify'), ['status' => 503]);
    }
    $response = wp_remote_get(DIDIT_API_URL . rawurlencode($session_id) . '/decision/', [
      'headers' => ['x-api-key' => $api_key],
      'timeout' => 15,
    ]);
    if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
      return new WP_Error('didit_confirmation_unavailable', __('Unable to confirm verification. Please try again.', 'didit-verify'), ['status' => 503]);
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    $status = $this->normalize_status(is_array($data) ? ($data['status'] ?? '') : '');
    if (!$status || ($data['session_id'] ?? '') !== $session_id) {
      return new WP_Error('didit_invalid_decision', __('Unable to confirm verification. Please try again.', 'didit-verify'), ['status' => 502]);
    }
    $data['status'] = $status;
    // When Didit answered, by its own clock: comparable with the time of a delivery.
    $data['answered_at'] = (int) strtotime((string) wp_remote_retrieve_header($response, 'date'));
    return $data;
  }

  /**
   * Read the decision Didit holds now and record it.
   *
   * Didit's clock, this server's clock and the order in which two requests finish cannot
   * say which of two answers is newer. The record's revision can: when it did not change
   * between asking Didit and recording the answer, the answer is newer than all that is
   * stored. When it did change, Didit is asked again.
   *
   * @param int  $event_timestamp Time of the signed delivery that caused the read, if any.
   * @param bool $keep_open       Return a still open decision without recording it.
   * @return array|WP_Error The decision; didit_confirmation_busy when it was not recorded.
   */
  private function read_and_record($session_id, array $record, int $event_timestamp = 0, bool $keep_open = false)
  {
    for ($attempt = 0; $attempt < 3; $attempt++) {
      $before = $this->fresh_session($session_id);
      $revision = is_array($before) ? (string) ($before['revision'] ?? '') : '';
      $asked_at = time();
      $decision = $this->fetch_decision($session_id);
      if (is_wp_error($decision)) {
        return $decision;
      }
      if ($keep_open && $this->status_is_open($decision['status'])) {
        $after = $this->fresh_session($session_id);
        if (!is_array($after)) {
          return new WP_Error('didit_session_mismatch', __('Start a new verification from this page.', 'didit-verify'), ['status' => 403]);
        }
        if ($revision === (string) ($after['revision'] ?? '')) {
          return $decision;
        }
        continue; // The answer may already have changed.
      }
      $report = array_merge(Didit_Verify_Report::summarize($decision), ['updated_at' => $asked_at]);
      if ($this->apply_confirmed_status($session_id, $this->with_decision_facts($record, $decision), $decision['status'], $event_timestamp, $report, $revision, $decision['answered_at'])) {
        return $decision;
      }
    }
    return new WP_Error('didit_confirmation_busy', __('Unable to confirm verification. Please try again.', 'didit-verify'), ['status' => 503]);
  }

  /**
   * Record a decision Didit confirmed, on the session, its user and its order.
   *
   * Browser confirmation and the webhook can arrive together, so the transition is made
   * under a per-session lock against the record as stored now, not as each request read
   * it before calling Didit: only the request that changes the status fires the hooks.
   *
   * @param int        $timestamp Didit's event time, 0 when no delivery caused this. Orders
   *                              deliveries among themselves, never against a read.
   * @param array|null $report    Didit_Verify_Report summary of the decision, when fetched.
   * @param string|null $revision  The record's revision before the decision was read; null for
   *                               a status that was not read from Didit.
   * @param int         $answered_at When Didit answered that read, by its own clock; 0 when unknown.
   * @return bool false when the caller must try again: the session stayed locked or changed
   *              since $revision, or its order does not have the status yet.
   */
  public function apply_confirmed_status($session_id, array $record, string $status, int $timestamp, $report = null, $revision = null, int $answered_at = 0): bool
  {
    return (bool) Didit_Verify_Lock::with($this->session_lock($session_id), function () use ($session_id, $record, $status, $timestamp, $report, $revision, $answered_at) {
      return $this->apply_status_locked((string) $session_id, $record, $status, $timestamp, $report, $revision, $answered_at);
    }, false);
  }

  private function apply_status_locked(string $session_id, array $record, string $status, int $timestamp, $report, $revision, int $answered_at): bool
  {
    // Read from the database, not from the copy this request may have cached before the
    // lock: otherwise two requests both see the old status and both fire completion.
    $stored = $this->fresh_session($session_id);
    if (!is_array($stored)) {
      // Erased while the decision was being read: nothing is written back.
      return true;
    }
    $current = (string) ($stored['revision'] ?? '');
    if (null !== $revision && $revision !== $current) {
      return false;
    }
    // Facts the caller just read from the decision join the stored record.
    foreach (['workflow_id', 'session_kind', 'workflow_lookup_at'] as $fact) {
      if (!empty($record[$fact])) {
        $stored[$fact] = $record[$fact];
      }
    }
    $record = $stored;
    // Records without a revision are from an earlier version, which stored the time of
    // this server's clock here: it says nothing about a delivery.
    $previous = '' === $current ? 0 : (int) ($record['event_timestamp'] ?? 0);
    $answered = (int) ($record['answered_at'] ?? 0);
    // The last status Didit confirmed; 'status' differs from it while a delivery is uncertain.
    $confirmed = (string) ($record['confirmed_status'] ?? $record['status'] ?? '');
    $uncertain = false;
    if (null === $revision) {
      // A delivery sent well before Didit's last answer was already part of that answer. The
      // margin covers the time an answer takes, in which a later status can be sent.
      if ($timestamp < $previous || ($answered && $timestamp < $answered - self::ANSWER_MARGIN)) {
        return true;
      }
      if ('Approved' !== $status && (!$answered || $timestamp <= $answered + self::ANSWER_MARGIN)) {
        // Sent around that answer, or its time is unknown: it may be older or newer.
        $uncertain = '' !== $confirmed;
        if ('Declined' === $confirmed || ($answered && 'Approved' !== $confirmed)) {
          // Nothing is granted, so the confirmed status stays until Didit can be read.
          $status = $confirmed;
        }
      }
    }
    // Completion hooks fire when the decision moves into a final status, not when a
    // replayed delivery or a later data.updated refresh repeats the same decision.
    $transition = !$uncertain && $status !== $confirmed;
    $record['status'] = $status;
    if ($uncertain) {
      // Grants nothing meanwhile. The confirmed decision is kept apart and Didit is asked again.
      $record['confirmed_status'] = $confirmed;
      $this->schedule_reconciliation($session_id, 1);
    } else {
      unset($record['confirmed_status']);
    }
    $record['event_timestamp'] = max($previous, $timestamp);
    $record['revision'] = $this->new_revision();
    if ($answered_at) {
      $record['answered_at'] = $answered_at;
    } elseif (null !== $revision) {
      unset($record['answered_at']);
    }
    if (is_array($report)) {
      $record['report'] = $report;
    }
    $this->store_session($session_id, $record);
    $user_id = (int) $record['user_id'];
    // A decision about the wrong kind of subject (a company where a person was asked
    // for, or the reverse) grants nothing; it can still revoke what this session granted.
    $grant_status = $this->grant_status($record, $status);
    if ($user_id) {
      $this->remember_workflow_session($user_id, $this->record_workflow($record), $session_id);
    }
    if ($user_id && 'business' === ($record['placement'] ?? '')) {
      if (
        (string) get_user_meta($user_id, '_didit_kyb_pending_session_id', true) === $session_id
        || (string) get_user_meta($user_id, '_didit_kyb_session_id', true) === $session_id
      ) {
        update_user_meta($user_id, '_didit_kyb_session_id', $session_id);
        update_user_meta($user_id, '_didit_kyb_status', $grant_status);
        update_user_meta($user_id, '_didit_kyb_verified_at', current_time('mysql'));
        if (is_array($report)) {
          update_user_meta($user_id, '_didit_kyb_report', $report);
        }
      }
    } elseif ($user_id && (
      // A new attempt must not prevent revocation of the session still granting access.
      (string) get_user_meta($user_id, '_didit_pending_session_id', true) === $session_id
      || (string) get_user_meta($user_id, '_didit_confirmed_session_id', true) === $session_id
    )) {
      update_user_meta($user_id, '_didit_session_id', $session_id);
      update_user_meta($user_id, '_didit_confirmed_session_id', $session_id);
      update_user_meta($user_id, '_didit_status', $grant_status);
      update_user_meta($user_id, '_didit_verified_at', current_time('mysql'));
      if ('Approved' === $grant_status) {
        update_user_meta($user_id, '_didit_verified', 1);
      } else {
        delete_user_meta($user_id, '_didit_verified');
      }
      if (is_array($report)) {
        update_user_meta($user_id, Didit_Verify_Report::META, $report);
      }
    }
    if ($user_id) {
      $this->update_workflow_approval($user_id, $this->record_workflow($record), $session_id, $grant_status);
    }
    if (!empty($record['owner']) && is_string($record['owner'])) {
      $this->update_visitor_approval($record['owner'], $this->record_workflow($record), $session_id, $grant_status);
    }
    $order_written = true;
    if (!empty($record['order_id']) && function_exists('wc_get_order')) {
      // Under the order's lock and against the order as stored now: an order whose Didit
      // data was erased no longer names this session and gets nothing back.
      $order_id = (int) $record['order_id'];
      $order_written = Didit_Verify_Lock::with(Didit_Verify_Actions::order_lock($order_id), function () use ($order_id, $session_id, $report, $grant_status) {
        $order = Didit_Verify_Actions::fresh_order($order_id);
        if ($order && (string) $order->get_meta('_didit_session_id') === $session_id) {
          if (is_array($report)) {
            $order->update_meta_data(Didit_Verify_Report::META, $report);
            $order->save();
          }
          $this->wc_apply_verification_to_order($order, $grant_status, 'verified-server');
          // WooCommerce reports no failed save, so the order is read back.
          $saved = Didit_Verify_Actions::fresh_order($order_id);
          return $saved && (string) $saved->get_meta('_didit_session_id') === $session_id
            && $grant_status === $this->confirmed_order_status($saved);
        }
        return true;
      }, false, 200);
    }
    if ($transition && in_array($grant_status, ['Approved', 'Declined'], true)) {
      do_action('didit_verification_completed', $user_id, $session_id, $grant_status);
    }
    return $order_written;
  }

  private function schedule_reconciliation(string $session_id, int $attempt)
  {
    if (function_exists('wp_schedule_single_event')) {
      wp_schedule_single_event(time() + min(6 * HOUR_IN_SECONDS, 5 * MINUTE_IN_SECONDS * 2 ** ($attempt - 1)), self::RECONCILE_HOOK, [$session_id, $attempt]);
    }
  }

  /** Ask Didit again about a session with an uncertain status, with increasing delays for up to two days. */
  public function reconcile_session($session_id, $attempt = 1)
  {
    $attempt = max(1, (int) $attempt);
    $record = $this->fresh_session($session_id);
    if (!is_array($record) || (1 === $attempt && empty($record['confirmed_status']))) {
      return;
    }
    if (is_wp_error($this->read_and_record($session_id, $record)) && $attempt < 14) {
      $this->schedule_reconciliation((string) $session_id, $attempt + 1);
    }
  }

  /** The user's latest session of each workflow, so each gate reads the status of its own workflow. */
  private function remember_workflow_session(int $user_id, string $workflow_id, string $session_id)
  {
    if ('' === $workflow_id) {
      return;
    }
    $map = get_user_meta($user_id, '_didit_workflow_sessions', true);
    $map = is_array($map) ? $map : [];
    if (($map[$workflow_id] ?? '') !== $session_id) {
      $map[$workflow_id] = $session_id;
      update_user_meta($user_id, '_didit_workflow_sessions', $map);
    }
  }

  /**
   * The user's status for one workflow: Approved while a confirmed approval of that
   * workflow stands, otherwise the status of their latest session of it ('' if none).
   * An approval of another workflow, such as an age check, says nothing here.
   */
  public function user_workflow_status(int $user_id, string $workflow_id, string $placement = 'default'): string
  {
    if (!$user_id || '' === $workflow_id) {
      return '';
    }
    if ($this->user_has_workflow_approval($user_id, $workflow_id, $placement)) {
      return 'Approved';
    }
    $map = get_user_meta($user_id, '_didit_workflow_sessions', true);
    $session_id = is_array($map) ? (string) ($map[$workflow_id] ?? '') : '';
    $record = $session_id ? $this->stored_session($session_id) : false;
    if (!is_array($record) || (int) ($record['user_id'] ?? 0) !== $user_id) {
      return '';
    }
    $status = $this->normalize_status($record['status'] ?? '');
    return 'Approved' === $status || !$this->record_kind_matches($record, $placement, false) ? '' : $status;
  }

  /**
   * Keep the user's approval per workflow, so an approval only opens the gates of the
   * workflow that produced it. A revocation removes the entry it granted.
   */
  private function update_workflow_approval(int $user_id, string $workflow_id, string $session_id, string $status)
  {
    if ('' === $workflow_id) {
      return;
    }
    $map = get_user_meta($user_id, '_didit_approved_workflows', true);
    $map = is_array($map) ? $map : [];
    if ('Approved' === $status) {
      $map[$workflow_id] = $session_id;
    } elseif (($map[$workflow_id] ?? '') === $session_id) {
      unset($map[$workflow_id]);
    } else {
      return;
    }
    if ($map) {
      update_user_meta($user_id, '_didit_approved_workflows', $map);
    } else {
      delete_user_meta($user_id, '_didit_approved_workflows');
    }
  }

  /**
   * The same per-workflow approvals for the browser that verified, so a visitor without
   * an account keeps an age approval while starting another check, such as checkout.
   */
  private function update_visitor_approval(string $owner, string $workflow_id, string $session_id, string $status)
  {
    if ('' === $workflow_id || !preg_match('/^[a-f0-9]{64}$/', $owner)) {
      return;
    }
    $key = 'didit_approved_' . $owner;
    $map = get_option($key, []);
    $map = is_array($map) ? $map : [];
    if ('Approved' === $status) {
      $map[$workflow_id] = $session_id;
    } elseif (($map[$workflow_id] ?? '') === $session_id) {
      unset($map[$workflow_id]);
    } else {
      return;
    }
    if ($map) {
      update_option($key, $map, false);
    } else {
      delete_option($key);
    }
  }

  /** Whether a confirmed Didit decision of this workflow currently approves the user. */
  /**
   * Whether a confirmed Didit decision of this workflow currently approves the user, for
   * the placement that asks ($placement decides whether a person or a company is needed).
   */
  public function user_has_workflow_approval(int $user_id, string $workflow_id, string $placement = 'default'): bool
  {
    if (!$user_id || '' === $workflow_id) {
      return false;
    }
    $map = get_user_meta($user_id, '_didit_approved_workflows', true);
    $session_id = is_array($map) ? (string) ($map[$workflow_id] ?? '') : '';
    if ($session_id && $this->record_approves($session_id, $this->stored_session($session_id), $workflow_id, $user_id, $placement)) {
      return true;
    }
    // Approvals recorded before 0.4.0 count for the workflow Didit says they ran.
    $legacy = (string) get_user_meta($user_id, '_didit_confirmed_session_id', true);
    return $legacy && $this->record_approves($legacy, $this->stored_session($legacy), $workflow_id, $user_id, $placement)
      && $this->is_user_verified($user_id);
  }

  /** Whether this browser holds an approval of the workflow, for visitors without an account. */
  public function visitor_has_workflow_approval(string $workflow_id, string $placement = 'default'): bool
  {
    $owner = $this->verification_owner();
    if ('' === $owner || '' === $workflow_id) {
      return false;
    }
    $map = get_option('didit_approved_' . $owner, []);
    $candidates = [is_array($map) ? (string) ($map[$workflow_id] ?? '') : '', (string) get_option($this->resume_key($owner), '')];
    foreach (array_unique(array_filter($candidates)) as $session_id) {
      $record = $this->stored_session($session_id);
      if ($this->session_belongs_to_request($record) && $this->record_approves($session_id, $record, $workflow_id, (int) ($record['user_id'] ?? 0), $placement)) {
        return true;
      }
    }
    return false;
  }

  /**
   * The workflow is resolved first: for a session created before 0.4.0 that also records
   * Didit's current decision, which is then the one judged.
   */
  private function record_approves(string $session_id, $record, string $workflow_id, int $user_id, string $placement): bool
  {
    if (!is_array($record) || (int) ($record['user_id'] ?? 0) !== $user_id
      || $this->session_workflow($session_id, $record) !== $workflow_id) {
      return false;
    }
    $record = $this->stored_session($session_id);
    return is_array($record)
      && (int) ($record['user_id'] ?? 0) === $user_id
      && 'Approved' === $this->normalize_status($record['status'] ?? '')
      && $this->record_kind_matches($record, $placement);
  }

  public function confirmed_user_status($user_id): string
  {
    $session_id = (string) get_user_meta($user_id, '_didit_confirmed_session_id', true);
    // Earlier versions accepted browser claims. Those values must never unlock content.
    if (!$session_id || $session_id !== (string) get_user_meta($user_id, '_didit_session_id', true)) {
      return '';
    }
    // Read the recorded decision so a revocation received before an upgrade also applies.
    $record = $this->stored_session($session_id);
    if (!is_array($record) || (int) ($record['user_id'] ?? 0) !== (int) $user_id) {
      return '';
    }
    // A person's status: a company decision, or one of unknown kind, never approves.
    return $this->grant_status($record, $this->normalize_status($record['status'] ?? ''), 'default');
  }

  public function is_user_verified($user_id): bool
  {
    return 'Approved' === $this->confirmed_user_status(absint($user_id));
  }

  public function rest_save_verification($request)
  {
    $input = $request->get_json_params();
    $session_id = $input['sessionId'] ?? '';
    $type = $input['type'] ?? '';
    if ('cancelled' === $type) {
      if ($this->session_belongs_to_request($this->stored_session($session_id), $this->validate_order_context($input))) {
        do_action('didit_verification_cancelled', get_current_user_id(), $session_id);
      }
      return rest_ensure_response(['saved' => false, 'status' => '']);
    }
    $status = $this->confirm_session($session_id, $this->validate_order_context($input));
    if (is_wp_error($status)) {
      return $status;
    }
    return rest_ensure_response(['saved' => true, 'status' => $status, 'sessionId' => $session_id]);
  }

  private function checkout_session_is_approved($session_id, $order = null): bool
  {
    $record = $this->stored_session($session_id);
    $workflow_id = Didit_Verify_Workflows::workflow_for('checkout');
    if ('' === $workflow_id || !$this->session_is_free($record, $order)
      || $this->session_workflow((string) $session_id, $record) !== $workflow_id) {
      return false;
    }
    $bound = $this->session_given_to($record, $order) ? $order : null;
    return 'Approved' === $this->confirm_session($session_id, $bound)
      && $this->record_kind_matches($this->stored_session($session_id), 'checkout');
  }

  /**
   * Use a session for one order. The session is read, judged and written under its lock,
   * together with the order: a later status arrives either before, and is judged here, or
   * after, and finds the order to update. Locks are always taken session first, then order.
   * An attempt that ended between the two writes is finished by the next one for that order.
   *
   * @return bool Whether the stored order now carries the approval.
   */
  private function attach_checkout_session($order, $session_id): bool
  {
    return (bool) Didit_Verify_Lock::with($this->session_lock($session_id), function () use ($order, $session_id) {
      $record = $this->fresh_session($session_id);
      if (!$this->session_is_free($record, $order) || 'Approved' !== $this->normalize_status($record['status'] ?? '')) {
        return false;
      }
      $record['consumed_order_id'] = $order->get_id();
      $record['order_id'] = $order->get_id();
      $this->store_session($session_id, $record);
      if (!$this->session_given_to($this->fresh_session($session_id), $order)) {
        return false;
      }
      $order->update_meta_data('_didit_session_id', $session_id);
      $order->update_meta_data('_didit_status', 'Approved');
      $order->update_meta_data('_didit_confirmed_session_id', $session_id);
      if (!empty($record['report']) && is_array($record['report'])) {
        $order->update_meta_data(Didit_Verify_Report::META, $record['report']);
      }
      $order->save();
      return $this->stored_order_is_approved($order->get_id(), $session_id);
    }, false, 200);
  }

  /** Whether this approval has been saved on both the session and the order. */
  private function stored_order_is_approved($order_id, string $session_id): bool
  {
    $order = Didit_Verify_Actions::fresh_order($order_id);
    $record = $this->fresh_session($session_id);
    return $order && $this->session_given_to($record, $order) && 'Approved' === ($record['status'] ?? '')
      && 'Approved' === $this->confirmed_order_status($order)
      && $session_id === (string) $order->get_meta('_didit_session_id');
  }

  /**
   * Give a new account the approval of its registration session, judged and written like above.
   *
   * @param string $owner The browser that verified and registered (verification_owner()).
   * @return bool|null Whether the account has the approval; null when that cannot be decided
   *                   yet, because the session stayed locked or its status is uncertain.
   */
  public function attach_registration_session(string $session_id, int $user_id, string $owner, int $attempts = 200)
  {
    return Didit_Verify_Lock::with($this->session_lock($session_id), function () use ($session_id, $user_id, $owner) {
      $record = $this->fresh_session($session_id);
      // Unused, or given to this same account by an attempt that did not finish.
      if (!is_array($record) || '' === $owner || !hash_equals((string) ($record['owner'] ?? ''), $owner) || !empty($record['order_id'])
        || !in_array((int) ($record['user_id'] ?? 0), [0, $user_id], true) || !in_array((int) ($record['consumed_user_id'] ?? 0), [0, $user_id], true)) {
        return false;
      }
      if ('registration' !== ($record['placement'] ?? '') || !Didit_Verify_Workflows::is_enabled('registration')
        || '' === $this->record_workflow($record) || $this->record_workflow($record) !== Didit_Verify_Workflows::workflow_for('registration')) {
        return false;
      }
      if (!empty($record['confirmed_status'])) {
        return null;
      }
      if ('Approved' !== $this->grant_status($record, $this->normalize_status($record['status'] ?? ''), 'registration')) {
        return false;
      }
      $record['user_id'] = $user_id;
      $record['consumed_user_id'] = $user_id;
      $this->store_session($session_id, $record);
      $saved = $this->fresh_session($session_id);
      if ((int) ($saved['consumed_user_id'] ?? 0) !== $user_id) {
        return null;
      }
      update_user_meta($user_id, '_didit_pending_session_id', $session_id);
      // The same decision, now with an account: not a new read and not a new delivery.
      return $this->apply_status_locked($session_id, $record, 'Approved', 0, $record['report'] ?? null,
        (string) ($record['revision'] ?? ''), (int) ($record['answered_at'] ?? 0));
    }, null, $attempts);
  }

  /**
   * Rebuild the canonical JSON form Didit signs for X-Signature-V2.
   *
   * Didit produces the signed string with
   * `json.dumps(payload, sort_keys=True, separators=(",", ":"), ensure_ascii=False)`.
   * Three PHP defaults break that reproduction and each one changes the bytes, so
   * the digest never matches if any is left alone:
   *
   * - an associative `json_decode` collapses empty objects (`{}`) into empty arrays,
   *   which re-encode as `[]` - Didit payloads carry empty maps routinely, so the
   *   value is decoded into stdClass here instead;
   * - `ksort` compares numeric-looking keys numerically, sorting `"9"` before `"10"`,
   *   while Python sorts by code point - hence SORT_STRING;
   * - `json_encode` escapes slashes and non-ASCII, which `ensure_ascii=False` does not.
   *
   * @param mixed $value Decoded payload node (objects as stdClass).
   * @return mixed Node with every object's keys recursively sorted.
   */
  private static function canonicalize_signed_payload($value)
  {
    if ($value instanceof stdClass) {
      $props = get_object_vars($value);
      ksort($props, SORT_STRING);
      $sorted = new stdClass();
      foreach ($props as $key => $item) {
        $sorted->{$key} = self::canonicalize_signed_payload($item);
      }
      return $sorted;
    }

    if (is_array($value)) {
      // JSON arrays keep their order; only object keys are sorted.
      return array_map(
        function ($item) {
          return self::canonicalize_signed_payload($item);
        },
        $value
      );
    }

    return $value;
  }

  /**
   * X-Signature-V2 - HMAC over the canonical JSON re-encoding of the body.
   *
   * Survives middleware that re-encodes the request body, which is the failure the
   * raw-bytes variant cannot recover from.
   */
  private static function verify_signature_v2($raw, $signature, $secret)
  {
    $decoded = json_decode($raw, false);
    if (JSON_ERROR_NONE !== json_last_error()) {
      return false;
    }

    $canonical = json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
      self::canonicalize_signed_payload($decoded),
      JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    if (false === $canonical) {
      return false;
    }

    return hash_equals(hash_hmac('sha256', $canonical, $secret), $signature);
  }

  /**
   * X-Signature (legacy) - HMAC over the exact bytes Didit transmitted.
   *
   * Only valid while nothing between Didit and PHP rewrites the body.
   */
  private static function verify_signature_raw($raw, $signature, $secret)
  {
    return hash_equals(hash_hmac('sha256', $raw, $secret), $signature);
  }

  /**
   * X-Signature-Simple - HMAC over "{timestamp}:{session_id}:{status}:{webhook_type}".
   *
   * Encoding-independent, so it survives anything, but it authenticates the envelope
   * only: every other field of the payload is unsigned under this variant. Callers
   * must treat the rest of the body as untrusted - see rest_webhook().
   */
  private static function verify_signature_simple(array $payload, $signature, $secret)
  {
    $canonical = implode(':', [
      (string) ($payload['timestamp'] ?? ''),
      (string) ($payload['session_id'] ?? ''),
      (string) ($payload['status'] ?? ''),
      (string) ($payload['webhook_type'] ?? ''),
    ]);

    return hash_equals(hash_hmac('sha256', $canonical, $secret), $signature);
  }

  /**
   * Verify a delivery against every signature variant Didit sends, strongest first.
   *
   * Didit sends X-Signature, X-Signature-V2 and X-Signature-Simple on every delivery,
   * but reverse proxies, CDN header rules and WordPress security plugins drop
   * individual `X-*` headers, and body-rewriting middleware invalidates the raw-bytes
   * digest even when its header arrives. Trying each variant means one surviving
   * header is enough.
   *
   * @return string Variant that verified ('v2', 'raw', 'simple'), or '' if none did.
   */
  private static function verify_webhook_signature($request, $raw, array $payload, $secret)
  {
    $v2 = $request->get_header('x_signature_v2');
    if (is_string($v2) && '' !== $v2 && self::verify_signature_v2($raw, $v2, $secret)) {
      return 'v2';
    }

    $legacy = $request->get_header('x_signature');
    if (is_string($legacy) && '' !== $legacy && self::verify_signature_raw($raw, $legacy, $secret)) {
      return 'raw';
    }

    $simple = $request->get_header('x_signature_simple');
    if (is_string($simple) && '' !== $simple && self::verify_signature_simple($payload, $simple, $secret)) {
      return 'simple';
    }

    return '';
  }

  public function rest_webhook($request)
  {
    $secret = get_option('didit_webhook_secret', '');
    if (!$secret) {
      return new WP_Error('not_configured', __('Webhook secret is not configured.', 'didit-verify'), ['status' => 501]);
    }

    $raw = $request->get_body();
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
      return new WP_Error('invalid_payload', __('Invalid webhook payload.', 'didit-verify'), ['status' => 400]);
    }

    // Prefer the body's `timestamp` over the X-Timestamp header: Didit sets both to
    // the same value, but only the body copy is covered by all three signatures, so
    // checking it rejects a replayed delivery re-sent with a freshened header. It also
    // keeps the freshness check working when a proxy strips X-Timestamp along with the
    // signature headers.
    $timestamp = (int) ($payload['timestamp'] ?? 0);
    if (!$timestamp) {
      $timestamp = (int) $request->get_header('x_timestamp');
    }

    if (!$timestamp || abs(time() - $timestamp) > 5 * MINUTE_IN_SECONDS) {
      return new WP_Error('invalid_request', __('Missing or stale webhook signature.', 'didit-verify'), ['status' => 401]);
    }

    $verified_with = self::verify_webhook_signature($request, $raw, $payload, $secret);
    if (!$verified_with) {
      if (get_option('didit_logging', false)) {
        error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
          'Didit webhook signature mismatch. Headers received: %s',
          implode(', ', array_filter([
            $request->get_header('x_signature_v2') ? 'X-Signature-V2' : '',
            $request->get_header('x_signature') ? 'X-Signature' : '',
            $request->get_header('x_signature_simple') ? 'X-Signature-Simple' : '',
            $request->get_header('x_timestamp') ? 'X-Timestamp' : '',
          ])) ?: 'none'
        ));
      }
      return new WP_Error('invalid_signature', __('Webhook signature mismatch.', 'didit-verify'), ['status' => 401]);
    }

    $type = (string) ($payload['webhook_type'] ?? '');
    if (!in_array($type, ['status.updated', 'data.updated'], true)) {
      return rest_ensure_response(['received' => true, 'ignored' => true]);
    }

    $session_id = sanitize_text_field($payload['session_id'] ?? '');
    $status = sanitize_text_field($payload['status'] ?? '');
    if (!$session_id || !$status) {
      return new WP_Error('invalid_payload', __('Invalid webhook payload.', 'didit-verify'), ['status' => 400]);
    }

    // Signed metadata can still originate in a public UniLink. Only a binding created
    // by this server is allowed to route an approval to a user or order.
    $record = $this->stored_session($session_id);
    $status = $this->normalize_status($status);
    if (!$record) {
      return rest_ensure_response(['received' => true]);
    }
    // Check results are read from Didit, never from the delivery: a reviewer edit or an
    // ongoing-monitoring update arrives as data.updated, and only its envelope is signed
    // under every signature variant.
    // The fetched decision is newer than any delivery, so its status and report are
    // recorded together, whatever the delivery's own time and status say.
    // Without an API key no decision can be read: revocations still apply from the
    // envelope, nothing is granted, and the 503 makes Didit retry once a key is set.
    $decision = $this->read_and_record($session_id, $record, $timestamp);
    if (is_wp_error($decision)) {
      if ('didit_confirmation_busy' === $decision->get_error_code()) {
        return new WP_Error('didit_decision_busy', __('Unable to read the decision. Retry later.', 'didit-verify'), ['status' => 503]);
      }
      // Revoking access is always safe to apply from the signed envelope; granting it
      // waits for the decision. Either way Didit retries the delivery, which fetches the
      // report again, so neither a stale nor a missing report is left behind.
      if ('status.updated' === $type && $status && 'Approved' !== $status) {
        $this->apply_confirmed_status($session_id, $record, $status, $timestamp);
      }
      return new WP_Error('didit_decision_unavailable', __('Unable to read the decision. Retry later.', 'didit-verify'), ['status' => 503]);
    }

    return rest_ensure_response(['received' => true]);
  }

  private function check_rate_limit()
  {
    $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? 'unknown'));

    if (is_user_logged_in()) {
      $user_id = get_current_user_id();
      $key = 'didit_rl_u_' . $user_id;
      $limit = 10;
      $window = HOUR_IN_SECONDS;
    } else {
      $key = 'didit_rl_ip_' . md5($ip);
      $limit = 3;
      $window = HOUR_IN_SECONDS;
    }

    $count = (int) get_transient($key);
    if ($count >= $limit) {
      return new WP_Error(
        'rate_limit',
        __('Too many verification requests. Please try again later.', 'didit-verify'),
        ['status' => 429]
      );
    }
    set_transient($key, $count + 1, $window);

    return true;
  }

  private function sanitize_contact_details(array $raw): array
  {
    $clean = [];
    $allowed = ['email', 'phone', 'send_notification_emails', 'email_lang'];
    foreach ($allowed as $field) {
      if (!isset($raw[$field])) {
        continue;
      }
      if ($field === 'email') {
        $clean[$field] = sanitize_email($raw[$field]);
      } elseif ($field === 'send_notification_emails') {
        $clean[$field] = (bool) $raw[$field];
      } else {
        $clean[$field] = sanitize_text_field($raw[$field]);
      }
    }
    return $clean;
  }

  private function sanitize_expected_details(array $raw): array
  {
    $clean = [];
    $allowed = [
      'first_name',
      'last_name',
      'date_of_birth',
      'gender',
      'nationality',
      'country',
      'address',
      'identification_number',
      'ip_address',
    ];
    foreach ($allowed as $field) {
      if (!empty($raw[$field])) {
        $clean[$field] = sanitize_text_field($raw[$field]);
      }
    }

    foreach (['country', 'nationality'] as $key) {
      if (!empty($clean[$key]) && strlen($clean[$key]) === 2) {
        $alpha3 = $this->country_alpha2_to_alpha3($clean[$key]);
        if ($alpha3) {
          $clean[$key] = $alpha3;
        }
      }
    }

    return $clean;
  }

  private function country_alpha2_to_alpha3(string $alpha2): string
  {
    $map = [
      'AF' => 'AFG',
      'AL' => 'ALB',
      'DZ' => 'DZA',
      'AS' => 'ASM',
      'AD' => 'AND',
      'AO' => 'AGO',
      'AG' => 'ATG',
      'AR' => 'ARG',
      'AM' => 'ARM',
      'AU' => 'AUS',
      'AT' => 'AUT',
      'AZ' => 'AZE',
      'BS' => 'BHS',
      'BH' => 'BHR',
      'BD' => 'BGD',
      'BB' => 'BRB',
      'BY' => 'BLR',
      'BE' => 'BEL',
      'BZ' => 'BLZ',
      'BJ' => 'BEN',
      'BT' => 'BTN',
      'BO' => 'BOL',
      'BA' => 'BIH',
      'BW' => 'BWA',
      'BR' => 'BRA',
      'BN' => 'BRN',
      'BG' => 'BGR',
      'BF' => 'BFA',
      'BI' => 'BDI',
      'KH' => 'KHM',
      'CM' => 'CMR',
      'CA' => 'CAN',
      'CV' => 'CPV',
      'CF' => 'CAF',
      'TD' => 'TCD',
      'CL' => 'CHL',
      'CN' => 'CHN',
      'CO' => 'COL',
      'KM' => 'COM',
      'CG' => 'COG',
      'CD' => 'COD',
      'CR' => 'CRI',
      'CI' => 'CIV',
      'HR' => 'HRV',
      'CU' => 'CUB',
      'CY' => 'CYP',
      'CZ' => 'CZE',
      'DK' => 'DNK',
      'DJ' => 'DJI',
      'DM' => 'DMA',
      'DO' => 'DOM',
      'EC' => 'ECU',
      'EG' => 'EGY',
      'SV' => 'SLV',
      'GQ' => 'GNQ',
      'ER' => 'ERI',
      'EE' => 'EST',
      'ET' => 'ETH',
      'FJ' => 'FJI',
      'FI' => 'FIN',
      'FR' => 'FRA',
      'GA' => 'GAB',
      'GM' => 'GMB',
      'GE' => 'GEO',
      'DE' => 'DEU',
      'GH' => 'GHA',
      'GR' => 'GRC',
      'GD' => 'GRD',
      'GT' => 'GTM',
      'GN' => 'GIN',
      'GW' => 'GNB',
      'GY' => 'GUY',
      'HT' => 'HTI',
      'HN' => 'HND',
      'HK' => 'HKG',
      'HU' => 'HUN',
      'IS' => 'ISL',
      'IN' => 'IND',
      'ID' => 'IDN',
      'IR' => 'IRN',
      'IQ' => 'IRQ',
      'IE' => 'IRL',
      'IL' => 'ISR',
      'IT' => 'ITA',
      'JM' => 'JAM',
      'JP' => 'JPN',
      'JO' => 'JOR',
      'KZ' => 'KAZ',
      'KE' => 'KEN',
      'KI' => 'KIR',
      'KP' => 'PRK',
      'KR' => 'KOR',
      'KW' => 'KWT',
      'KG' => 'KGZ',
      'LA' => 'LAO',
      'LV' => 'LVA',
      'LB' => 'LBN',
      'LS' => 'LSO',
      'LR' => 'LBR',
      'LY' => 'LBY',
      'LI' => 'LIE',
      'LT' => 'LTU',
      'LU' => 'LUX',
      'MO' => 'MAC',
      'MK' => 'MKD',
      'MG' => 'MDG',
      'MW' => 'MWI',
      'MY' => 'MYS',
      'MV' => 'MDV',
      'ML' => 'MLI',
      'MT' => 'MLT',
      'MH' => 'MHL',
      'MR' => 'MRT',
      'MU' => 'MUS',
      'MX' => 'MEX',
      'FM' => 'FSM',
      'MD' => 'MDA',
      'MC' => 'MCO',
      'MN' => 'MNG',
      'ME' => 'MNE',
      'MA' => 'MAR',
      'MZ' => 'MOZ',
      'MM' => 'MMR',
      'NA' => 'NAM',
      'NR' => 'NRU',
      'NP' => 'NPL',
      'NL' => 'NLD',
      'NZ' => 'NZL',
      'NI' => 'NIC',
      'NE' => 'NER',
      'NG' => 'NGA',
      'NO' => 'NOR',
      'OM' => 'OMN',
      'PK' => 'PAK',
      'PW' => 'PLW',
      'PA' => 'PAN',
      'PG' => 'PNG',
      'PY' => 'PRY',
      'PE' => 'PER',
      'PH' => 'PHL',
      'PL' => 'POL',
      'PT' => 'PRT',
      'PR' => 'PRI',
      'QA' => 'QAT',
      'RO' => 'ROU',
      'RU' => 'RUS',
      'RW' => 'RWA',
      'KN' => 'KNA',
      'LC' => 'LCA',
      'VC' => 'VCT',
      'WS' => 'WSM',
      'SM' => 'SMR',
      'ST' => 'STP',
      'SA' => 'SAU',
      'SN' => 'SEN',
      'RS' => 'SRB',
      'SC' => 'SYC',
      'SL' => 'SLE',
      'SG' => 'SGP',
      'SK' => 'SVK',
      'SI' => 'SVN',
      'SB' => 'SLB',
      'SO' => 'SOM',
      'ZA' => 'ZAF',
      'ES' => 'ESP',
      'LK' => 'LKA',
      'SD' => 'SDN',
      'SR' => 'SUR',
      'SZ' => 'SWZ',
      'SE' => 'SWE',
      'CH' => 'CHE',
      'SY' => 'SYR',
      'TW' => 'TWN',
      'TJ' => 'TJK',
      'TZ' => 'TZA',
      'TH' => 'THA',
      'TL' => 'TLS',
      'TG' => 'TGO',
      'TO' => 'TON',
      'TT' => 'TTO',
      'TN' => 'TUN',
      'TR' => 'TUR',
      'TM' => 'TKM',
      'TV' => 'TUV',
      'UG' => 'UGA',
      'UA' => 'UKR',
      'AE' => 'ARE',
      'GB' => 'GBR',
      'US' => 'USA',
      'UY' => 'URY',
      'UZ' => 'UZB',
      'VU' => 'VUT',
      'VE' => 'VEN',
      'VN' => 'VNM',
      'YE' => 'YEM',
      'ZM' => 'ZMB',
      'ZW' => 'ZWE',
      'PS' => 'PSE',
      'XK' => 'XKX',
      'SS' => 'SSD',
    ];
    $alpha2 = strtoupper($alpha2);
    return $map[$alpha2] ?? '';
  }

  private function wc_mode(): string
  {
    $mode = get_option('didit_wc_mode', '');
    if ('' === $mode) {
      return get_option('didit_wc_required', false) ? 'checkout' : 'off';
    }
    return in_array($mode, ['checkout', 'after_purchase'], true) ? $mode : 'off';
  }

  private function wc_scope(): string
  {
    $scope = get_option('didit_wc_scope', 'all');
    return in_array($scope, ['include', 'exclude'], true) ? $scope : 'all';
  }

  private function wc_product_is_selected(int $product_id): bool
  {
    return $product_id && 'yes' === get_post_meta($product_id, '_didit_verify', true);
  }

  private function wc_items_require_verification(array $product_ids): bool
  {
    $scope = $this->wc_scope();
    if ('all' === $scope) {
      return true;
    }
    foreach ($product_ids as $product_id) {
      $selected = $this->wc_product_is_selected(absint($product_id));
      if ('include' === $scope ? $selected : !$selected) {
        return true;
      }
    }
    return false;
  }

  private function wc_cart_requires_verification(): bool
  {
    if ('all' === $this->wc_scope()) {
      return true;
    }
    if (!function_exists('WC')) {
      return true;
    }
    if (null === WC()->cart && function_exists('wc_load_cart')) {
      wc_load_cart();
    }
    if (null === WC()->cart) {
      return true;
    }
    $product_ids = [];
    foreach (WC()->cart->get_cart() as $item) {
      $product_ids[] = absint($item['product_id'] ?? 0);
    }
    return $this->wc_items_require_verification($product_ids);
  }

  private function wc_order_requires_verification($order): bool
  {
    if ('all' === $this->wc_scope()) {
      return true;
    }
    $product_ids = [];
    foreach ($order->get_items() as $item) {
      if (is_callable([$item, 'get_product_id'])) {
        $product_ids[] = absint($item->get_product_id());
      }
    }
    return $this->wc_items_require_verification($product_ids);
  }

  private function confirmed_order_status($order): string
  {
    $session_id = (string) $order->get_meta('_didit_confirmed_session_id');
    return $session_id && $session_id === (string) $order->get_meta('_didit_session_id')
      ? (string) $order->get_meta('_didit_status') : '';
  }

  private function wc_apply_verification_to_order($order, string $status, string $source): bool
  {
    $changed = (string) $this->confirmed_order_status($order) !== $status;
    $order->update_meta_data('_didit_confirmed_session_id', (string) $order->get_meta('_didit_session_id'));

    if ($changed) {
      $order->update_meta_data('_didit_status', $status);
      Didit_Verify_Actions::add_result_note($order, sprintf(
        /* translators: 1: verification status, 2: source (browser/webhook). */
        __('Didit: verification status "%1$s" (via %2$s).', 'didit-verify'),
        $status,
        $source
      ));
    }

    if ('Approved' === $status && 'verified-server' === $source) {
      // Identity is resolved, but other outstanding reasons (an AML hold) keep the order on hold.
      Didit_Verify_Actions::remove_hold_reason($order, 'identity');
      $order->save();
      $released = Didit_Verify_Actions::release_hold($order, __('Didit: identity verified - order released.', 'didit-verify'));
      if (!$released && $changed && 'yes' === $order->get_meta('_didit_held') && $order->has_status('on-hold')) {
        Didit_Verify_Actions::add_result_note($order, __('Didit: identity verified - the order stays on hold until the other Didit checks are resolved.', 'didit-verify'));
      }
    } elseif ($changed) {
      $order->save();
    }

    return $changed;
  }

  private function wc_order_verification_url($order): string
  {
    return $order->get_customer_id()
      ? $order->get_view_order_url()
      : $order->get_checkout_order_received_url();
  }

  private function resolve_vendor_data(string $owner): string
  {
    $mode = get_option('didit_vendor_data_mode', 'user_id');
    $prefix = get_option('didit_vendor_data_prefix', '');

    // Keep retries stable without sending the browser's local ownership key to Didit.
    if (!is_user_logged_in()) {
      if (!in_array($mode, ['user_id', 'custom'], true)) {
        return '';
      }
      $guest = 'guest-' . hash_hmac('sha256', 'didit-guest|' . $owner, wp_salt('auth'));
      return 'custom' === $mode ? $prefix . $guest : $guest;
    }

    switch ($mode) {
      case 'user_id':
        return 'wp-' . get_current_user_id();

      case 'user_email':
        return wp_get_current_user()->user_email;

      case 'custom':
        return $prefix . get_current_user_id();

      case 'none':
      default:
        return '';
    }
  }

  public function enqueue_scripts()
  {
    $this->enqueue_sdk_styles();

    if (!$this->page_needs_sdk()) {
      return;
    }

    $this->enqueue_sdk_assets();
  }

  public function enqueue_sdk_assets()
  {
    $this->enqueue_sdk_styles();
    $this->enqueue_sdk_scripts();
  }

  private function enqueue_sdk_styles()
  {
    if ($this->sdk_styles_enqueued) {
      return;
    }

    $this->sdk_styles_enqueued = true;


    wp_enqueue_style('didit-verify', DIDIT_VERIFY_URL . 'assets/css/didit-verify.css', [], DIDIT_VERIFY_VERSION);

    $bg = esc_attr(get_option('didit_btn_bg_color', '#111111'));
    $tc = esc_attr(get_option('didit_btn_text_color', '#ffffff'));
    $rad = (int) get_option('didit_btn_border_radius', 999);
    $pv = (int) get_option('didit_btn_padding_v', 12);
    $ph = (int) get_option('didit_btn_padding_h', 24);
    $fs = (int) get_option('didit_btn_font_size', 16);

    $css = ".didit-verify-btn{background:{$bg};color:{$tc};border:1px solid #666;border-radius:{$rad}px;padding:{$pv}px {$ph}px;font-size:{$fs}px;font-weight:500;font-family:inherit;cursor:pointer;line-height:1.4;transition:opacity .2s,box-shadow .2s;}"
      . ".didit-verify-btn:hover{opacity:.9;box-shadow:none;}"
      . ".didit-verify-btn:disabled{opacity:.5;cursor:not-allowed;box-shadow:none;}"
      . ".didit-verify-btn.didit-verified{background:#dcfce7;color:#166534;border-color:#86efac;opacity:1;}"
      . ".didit-verify-btn.didit-in-review{background:#fef3c7;color:#92400e;border-color:#fcd34d;opacity:1;}"
      . ".didit-verify-btn.didit-declined{background:{$bg};}";

    wp_add_inline_style('didit-verify', $css);
  }

  private function enqueue_sdk_scripts()
  {
    if ($this->sdk_scripts_enqueued) {
      return;
    }

    $this->sdk_scripts_enqueued = true;

    $sdk_url = apply_filters('didit_sdk_url', DIDIT_VERIFY_URL . 'assets/js/didit-sdk.umd.min.js');

    wp_enqueue_script('didit-sdk', $sdk_url, [], DIDIT_VERIFY_VERSION, true);
    wp_enqueue_script('didit-verify', DIDIT_VERIFY_URL . 'assets/js/didit-verify.js', ['didit-sdk'], DIDIT_VERIFY_VERSION, true);

    wp_localize_script('didit-verify', 'diditConfig', [
      'mode' => get_option('didit_mode', 'unilink'),
      'unilinkUrl' => get_option('didit_unilink_url', ''),
      'restUrl' => esc_url_raw(rest_url('didit/v1/session')),
      'nonce' => wp_create_nonce('wp_rest'),
      'sendBilling' => (bool) get_option('didit_wc_send_billing', true),
      'displayMode' => get_option('didit_display_mode', 'modal'),
      'showCloseButton' => (bool) get_option('didit_show_close_btn', true),
      'showExitConfirmation' => (bool) get_option('didit_exit_confirmation', true),
      'closeModalOnComplete' => (bool) get_option('didit_close_on_complete', false),
      'loggingEnabled' => (bool) get_option('didit_logging', false),
      'i18n' => [
        'creatingSession' => __('Creating session…', 'didit-verify'),
        'inReview' => __('Your verification is being reviewed. Check again shortly.', 'didit-verify'),
        'confirming' => __('Confirming verification…', 'didit-verify'),
        'checkStatus' => __('Check status', 'didit-verify'),
        'approved' => __('Identity verified. You can continue.', 'didit-verify'),
        'declined' => __('Verification declined. Please try again.', 'didit-verify'),
        'expired' => __('Verification expired. Please start again.', 'didit-verify'),
        'submitted' => __('Verification submitted. Your result is available from the service provider.', 'didit-verify'),
        'verificationError' => __('Verification error:', 'didit-verify'),
        'noUrl' => __('No verification URL returned', 'didit-verify'),
      ],
    ]);
  }

  private function page_needs_sdk()
  {
    if (function_exists('is_checkout') && is_checkout() && 'checkout' === $this->wc_mode() && $this->wc_cart_requires_verification()) {
      return true;
    }
    if (
      'after_purchase' === $this->wc_mode() && function_exists('is_order_received_page')
      && (is_order_received_page() || is_wc_endpoint_url('view-order'))
    ) {
      return true;
    }
    global $post;
    if (is_a($post, 'WP_Post')) {
      foreach (['didit_verify', 'didit_gate'] as $sc) {
        if (has_shortcode($post->post_content, $sc)) {
          return true;
        }
      }
    }
    return false;
  }

  public function render_shortcode($atts)
  {
    $this->enqueue_sdk_assets();

    static $instance = 0;
    $instance++;

    $btn_text = $this->btn_text();
    $btn_success = $this->btn_success_text();

    $a = shortcode_atts([
      'text' => $btn_text,
      'success_text' => $btn_success,
      'mode' => '',
      'placement' => 'default',
    ], $atts, 'didit_verify');
    $placement = Didit_Verify_Workflows::is_placement((string) $a['placement']) ? (string) $a['placement'] : 'default';

    $display = $a['mode'] ? $a['mode'] : get_option('didit_display_mode', 'modal');
    $is_embedded = ('embedded' === $display);
    $container_id = 'didit-embed-' . $instance;
    $container_attr = $is_embedded ? sprintf(' data-container="%s"', esc_attr($container_id)) : '';
    if ('redirect' === $display) {
      $container_attr .= ' data-display="redirect"';
    }
    if ('default' !== $placement) {
      $container_attr .= sprintf(' data-placement="%s"', esc_attr($placement));
    }

    $embed_html = $is_embedded
      ? sprintf('<div class="didit-embed-container" id="%s"></div>', esc_attr($container_id))
      : '';

    return sprintf(
      '<div class="didit-verify-wrap">
        <button type="button" class="didit-verify-btn" data-text="%s" data-success="%s"%s>%s</button>
        %s
      </div>',
      esc_attr($a['text']),
      esc_attr($a['success_text']),
      $container_attr,
      esc_html($a['text']),
      $embed_html
    );
  }

  public function render_status_shortcode($atts)
  {
    $a = shortcode_atts([
      'verified_text' => __('Identity Verified', 'didit-verify'),
      'unverified_text' => __('Not Verified', 'didit-verify'),
      'declined_text' => __('Verification Declined', 'didit-verify'),
      'pending_text' => __('Verification In Review', 'didit-verify'),
      'login_text' => __('Please log in', 'didit-verify'),
    ], $atts, 'didit_status');

    if (!is_user_logged_in()) {
      return sprintf('<span class="didit-status didit-not-logged-in">%s</span>', esc_html($a['login_text']));
    }

    // The status of the workflow these shortcodes run, not of any other check.
    $status = $this->user_workflow_status(get_current_user_id(), Didit_Verify_Workflows::workflow_for('default'));

    if ('Approved' === $status) {
      return sprintf('<span class="didit-status didit-status-approved" style="color:#41D97F;">%s</span>', esc_html($a['verified_text']));
    }
    if ('Declined' === $status) {
      return sprintf('<span class="didit-status didit-status-declined" style="color:#FF4141;">%s</span>', esc_html($a['declined_text']));
    }
    if ($status && 'Approved' !== $status && 'Declined' !== $status) {
      return sprintf('<span class="didit-status didit-status-pending" style="color:#F59E0B;">%s</span>', esc_html($a['pending_text']));
    }

    return sprintf('<span class="didit-status didit-unverified">%s</span>', esc_html($a['unverified_text']));
  }

  public function render_gate_shortcode($atts, $content = null)
  {
    $a = shortcode_atts([
      'message' => __('Please verify your identity to access this content.', 'didit-verify'),
    ], $atts, 'didit_gate');

    if (!is_user_logged_in()) {
      return sprintf(
        '<div class="didit-gate didit-gate-locked"><p>%s</p></div>',
        esc_html__('Please log in to access this content.', 'didit-verify')
      );
    }

    // Only an approval of the gate's own workflow unlocks it: passing an age check
    // configured for products does not open content protected by the identity check.
    $status = $this->user_workflow_status(get_current_user_id(), Didit_Verify_Workflows::workflow_for('default'));
    if ('Approved' === $status) {
      return '<div class="didit-gate didit-gate-unlocked">' . do_shortcode($content) . '</div>';
    }

    if ($status && 'Approved' !== $status && 'Declined' !== $status) {
      return sprintf(
        '<div class="didit-gate didit-gate-locked"><p style="color:#F59E0B;">%s</p></div>',
        esc_html__('Your identity verification is being reviewed. Please check back shortly.', 'didit-verify')
      );
    }

    return sprintf(
      '<div class="didit-gate didit-gate-locked"><p>%s</p>%s</div>',
      esc_html($a['message']),
      $this->render_shortcode([])
    );
  }

  public function users_column($columns)
  {
    $columns['didit_verified'] = __('Didit', 'didit-verify');
    if (get_option('didit_business_enabled', false)) {
      $columns['didit_kyb'] = __('Didit KYB', 'didit-verify');
    }
    return $columns;
  }

  public function users_column_content($output, $column_name, $user_id)
  {
    if ('didit_kyb' === $column_name) {
      return $this->admin_status_badge((string) get_user_meta($user_id, '_didit_kyb_status', true));
    }
    if ('didit_verified' !== $column_name) {
      return $output;
    }
    $status = $this->confirmed_user_status($user_id);
    $date = get_user_meta($user_id, '_didit_verified_at', true);

    if ('Approved' === $status) {
      /* translators: %s: date when user was verified */
      $title = $date ? sprintf(__('Verified on %s', 'didit-verify'), $date) : __('Approved', 'didit-verify');
      return $this->admin_status_badge($status, $title);
    }
    if ('Declined' === $status) {
      /* translators: %s: date when the verification was declined */
      $title = $date ? sprintf(__('Declined on %s', 'didit-verify'), $date) : __('Declined', 'didit-verify');
      return $this->admin_status_badge($status, $title);
    }
    if ($status) {
      /* translators: %s: date when the verification status was last updated */
      $title = $date ? sprintf(__('Updated on %s', 'didit-verify'), $date) : $status;
      return $this->admin_status_badge($status, $title);
    }

    return $this->admin_status_badge('');
  }

  public function admin_status_badge($status, $title = '')
  {
    $styles = ['Approved' => 'approved', 'Declined' => 'declined', 'In Review' => 'review', 'Resubmitted' => 'review'];
    $label = $status ?: __('Not verified', 'didit-verify');
    return '<span class="didit-admin-status didit-admin-status-' . esc_attr($styles[$status] ?? 'pending') . '" title="' . esc_attr($title ?: $label) . '">' . esc_html($label) . '</span>';
  }

  public function wc_hooks()
  {
    add_action('woocommerce_admin_order_data_after_billing_address', [$this, 'wc_show_order_meta']);
    add_action('didit_wc_verification_reminder', [$this, 'wc_send_verification_reminder']);

    add_action('woocommerce_product_options_advanced', [$this, 'wc_product_verification_field']);
    add_action('woocommerce_admin_process_product_object', [$this, 'wc_product_save_verification_field']);

    if ('checkout' === $this->wc_mode()) {
      $hooks = [
        'before_checkout' => 'woocommerce_before_checkout_form',
        'after_billing' => 'woocommerce_after_checkout_billing_form',
        'after_order_notes' => 'woocommerce_after_order_notes',
        'before_submit' => 'woocommerce_review_order_before_submit',
      ];
      $position = get_option('didit_wc_position', 'before_submit');
      $hook = $hooks[$position] ?? $hooks['before_submit'];

      add_action($hook, [$this, 'wc_checkout_field']);
      add_action('woocommerce_checkout_process', [$this, 'wc_validate_checkout']);
      add_action('woocommerce_checkout_update_order_meta', [$this, 'wc_save_order_meta']);
      add_action('woocommerce_new_order', [$this, 'wc_note_new_order']);
      add_action('woocommerce_resume_order', [$this, 'wc_note_resumed_order']);

      add_filter('render_block_woocommerce/checkout-actions-block', [$this, 'wc_block_checkout_field']);
      add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'wc_block_validate_checkout'], 10, 2);
      add_action('woocommerce_store_api_checkout_order_processed', [$this, 'wc_block_save_order_meta']);
    }

    if ('off' !== $this->wc_mode()) {
      add_action('woocommerce_before_pay_action', [$this, 'wc_validate_order_pay']);
      add_action('before_woocommerce_pay', [$this, 'wc_guard_order_pay_page'], 5);
    }

    if ('after_purchase' === $this->wc_mode()) {
      add_action('woocommerce_thankyou', [$this, 'wc_post_purchase_box_echo'], 9);
      add_filter('render_block_woocommerce/order-confirmation-status', [$this, 'wc_block_confirmation_box'], 10, 1);
      add_action('woocommerce_view_order', [$this, 'wc_post_purchase_box_echo'], 5);

      add_action('woocommerce_checkout_order_processed', [$this, 'wc_mark_order_pending_verification'], 10, 1);
      add_action('woocommerce_store_api_checkout_order_processed', [$this, 'wc_mark_order_pending_verification'], 10, 1);
      add_action('woocommerce_order_status_changed', [$this, 'wc_maybe_hold_order'], 20, 4);
      add_action('woocommerce_order_status_changed', [$this, 'wc_remind_when_placed'], 22, 4);
      add_action(Didit_Verify_Actions::PLACEMENT_HOOK, [$this, 'wc_remind_when_placed']);
      add_action('woocommerce_email_order_details', [$this, 'wc_email_verification_link'], 5, 4);
    }
  }

  public function wc_product_verification_field()
  {
    echo '<div class="options_group">';
    woocommerce_wp_checkbox([
      'id' => '_didit_verify',
      'label' => __('Didit verification', 'didit-verify'),
      'description' => __('Select this product for the "Only selected products" / "All products except selected" scope in the Didit Verify settings.', 'didit-verify'),
    ]);
    echo '</div>';
  }

  public function wc_product_save_verification_field($product)
  {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product-edit nonce before firing this hook.
    $product->update_meta_data('_didit_verify', isset($_POST['_didit_verify']) ? 'yes' : 'no');
  }

  /**
   * Extra attributes the frontend needs to render this button outside a frame.
   */
  private function button_attributes(bool $is_embedded): string
  {
    if ($is_embedded) {
      return ' data-container="didit-wc-embed"';
    }
    return 'redirect' === get_option('didit_display_mode', 'modal') ? ' data-display="redirect"' : '';
  }

  /**
   * The checkout button. With $approved (this browser's approved checkout session) it
   * renders as done and carries the session, which the script copies into the classic
   * field and the block checkout's data.
   */
  private function checkout_button(string $text, string $success, string $attrs, string $approved): string
  {
    if ('' !== $approved) {
      return sprintf(
        '<button type="button" class="didit-verify-btn didit-verified" disabled data-text="%1$s" data-success="%2$s" data-wc="1" data-placement="checkout" data-session-id="%3$s"%4$s>%5$s</button>',
        esc_attr($text),
        esc_attr($success),
        esc_attr($approved),
        $attrs,
        esc_html($success)
      );
    }
    return sprintf(
      '<button type="button" class="didit-verify-btn" data-text="%1$s" data-success="%2$s" data-wc="1" data-placement="checkout"%3$s>%4$s</button>',
      esc_attr($text),
      esc_attr($success),
      $attrs,
      esc_html($text)
    );
  }

  public function wc_checkout_field()
  {
    if ('checkout' !== $this->wc_mode() || !$this->wc_cart_requires_verification()) {
      return;
    }
    ?>
    <?php
    $this->enqueue_sdk_assets();
    $is_embedded = ('embedded' === get_option('didit_display_mode', 'modal'));
    $button_attrs = $this->button_attributes($is_embedded);
    $btn_text = $this->btn_text();
    $btn_success = $this->btn_success_text();
    $approved = $this->visitor_checkout_approval();
    ?>
    <div id="didit-wc-verify" class="didit-verify-wrap didit-wc-verification">
      <h3 style="margin-top:0;"><?php echo esc_html($this->wc_box_title()); ?></h3>
      <p class="didit-verification-description">
        <?php echo esc_html($this->wc_checkout_text()); ?>
      </p>
      <?php echo $this->checkout_button($btn_text, $btn_success, $button_attrs, $approved); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in checkout_button(). ?>
      <input type="hidden" name="didit_session_id" id="didit_session_id" value="<?php echo esc_attr($approved); ?>" />
      <?php if ($is_embedded): ?>
        <div class="didit-embed-container" id="didit-wc-embed"></div>
      <?php endif; ?>
    </div>
    <?php
  }

  public function wc_validate_checkout()
  {
    if ('checkout' !== $this->wc_mode() || !$this->wc_cart_requires_verification()) {
      return;
    }
    $posted = isset($_POST['didit_session_id']) ? sanitize_text_field(wp_unslash($_POST['didit_session_id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce; the value is checked against this browser's session.
    // WooCommerce may resume this order. Attachment still checks the actual order ID.
    $session = function_exists('WC') ? (WC()->session ?? null) : null;
    $awaiting = $session ? (int) $session->get('order_awaiting_payment') : 0;
    $retry = $awaiting ? wc_get_order($awaiting) : null;
    $this->checkout_session = $this->approved_checkout_session($posted, $retry && $retry->has_status(['pending', 'failed']) ? $retry : null);

    if ('' === $this->checkout_session) {
      wc_add_notice(
        __('Please complete identity verification before placing your order.', 'didit-verify'),
        'error'
      );
    }
  }

  /** Orders created in this request, and those of an earlier one it continues. */
  private $new_orders = [];
  private $resumed_orders = [];

  public function wc_note_new_order($order_id)
  {
    $this->new_orders[(int) $order_id] = true;
  }

  public function wc_note_resumed_order($order_id)
  {
    $this->resumed_orders[(int) $order_id] = true;
  }

  public function wc_save_order_meta($order_id)
  {
    $validated = $this->checkout_session;
    $this->checkout_session = '';
    // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $session_id = $validated ?: $this->checkout_session_for_request(sanitize_text_field(wp_unslash($_POST['didit_session_id'] ?? '')));
    $order = wc_get_order($order_id);
    if ($session_id && (!$order || !$this->attach_checkout_session($order, $session_id)) && $validated
      && !$this->stored_order_is_approved($order_id, $session_id)) {
      // An order this request created becomes a draft, which the order-pay page checks and
      // WooCommerce removes later. An order that existed before keeps its status.
      $order = Didit_Verify_Actions::fresh_order($order_id);
      if ($order && $order->has_status('pending') && isset($this->new_orders[(int) $order_id]) && !isset($this->resumed_orders[(int) $order_id])) {
        $order->set_status('checkout-draft');
        $order->save();
      }
      // WooCommerce shows the message at checkout and takes no payment.
      throw new \Exception(__('Please complete identity verification before placing your order.', 'didit-verify')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce escapes notices.
    }
  }

  public function wc_show_order_meta($order)
  {
    $session_id = (string) $order->get_meta('_didit_session_id');
    if ($session_id) {
      $status = (string) $this->confirmed_order_status($order);
      printf(
        '<div class="didit-admin-order"><strong>%s</strong> %s%s</div>',
        esc_html__('Didit Verification:', 'didit-verify'),
        $this->admin_status_badge($status), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper.
        Didit_Verify_Report::render($order->get_meta(Didit_Verify_Report::META), $session_id) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper.
      );
    }
    Didit_Verify_Actions::render_order_results($order);
  }

  /**
   * WordPress runs erasers in list order. WooCommerce's order eraser anonymises the
   * billing email this eraser uses to find guest orders, so Didit's eraser goes first.
   */
  public function register_eraser($erasers)
  {
    $erasers = is_array($erasers) ? $erasers : [];
    unset($erasers['didit-verify']);
    return [
      'didit-verify' => [
        'eraser_friendly_name' => __('Didit verification', 'didit-verify'),
        'callback' => [$this, 'erase_personal_data'],
      ],
    ] + $erasers;
  }

  /**
   * Delete a person's Didit results from this site: every session record bound to their
   * account or to their orders (current and superseded), the verification status and
   * check summaries on their account and on every order placed with their email or
   * account (guest orders included), the plugin's result notes on those orders, and
   * their sign-in link. Each verification, AML screening and phone or email check is
   * first deleted at Didit through the API (as a privacy erasure); a local record goes
   * once Didit confirms, so a failed call can be finished by running the erasure again.
   * Orders are processed in pages, as WordPress asks erasers to do.
   */
  public function erase_personal_data($email, $page = 1)
  {
    $per_page = 50;
    $page = max(1, (int) $page);
    $user = get_user_by('email', $email);
    $user_id = $user ? (int) $user->ID : 0;
    $removed = false;
    $retained = false;

    // Progress is kept between eraser pages: first the orders, 50 per page, then the
    // stored sessions, one bounded batch per page from where the previous page stopped.
    $state_key = 'didit_erase_' . md5(strtolower((string) $email));
    $state = 1 === $page ? false : get_transient($state_key);
    if (!is_array($state)) {
      $state = ['orders_done' => false, 'order_page' => 0, 'order_ids' => [], 'cursor' => ''];
    }

    if (!$state['orders_done']) {
      $orders = [];
      if (function_exists('wc_get_orders')) {
        $orders = wc_get_orders([
          'customer' => array_values(array_filter([$email, $user_id])),
          'limit' => $per_page,
          'paged' => $state['order_page'] + 1,
          'orderby' => 'ID',
          'order' => 'ASC',
          'type' => 'shop_order',
        ]);
        $orders = is_array($orders) ? $orders : [];
      }
      foreach ($orders as $order) {
        $state['order_ids'][] = (int) $order->get_id();
        $erased = $this->erase_order_results($order);
        $removed = $erased['removed'] || $removed;
        $retained = $erased['retained'] || $retained;
      }
      $state['order_page']++;
      $state['orders_done'] = count($orders) < $per_page;
    }

    if (1 === $page && $user_id) {
      if (Didit_Verify_Api::delete_sessions($this->user_didit_session_ids($user_id))) {
        // Kept until Didit confirms, so running the erasure again can finish the job.
        $retained = true;
      } else {
        $waiting = get_user_meta($user_id, Didit_Verify_Placements::WAITING_META, true);
        $waiting = is_array($waiting) ? (string) ($waiting['session'] ?? '') : '';
        $record = $this->stored_session($waiting);
        if (is_array($record)) {
          $this->delete_session_record($waiting, $record);
        }
        foreach ($this->didit_user_meta_keys($user_id) as $key) {
          $removed = delete_user_meta($user_id, $key) || $removed;
        }
      }
    }

    $done = false;
    if ($state['orders_done']) {
      if ($user_id || $state['order_ids']) {
        $batch = $this->erase_session_records($user_id, $state['order_ids'], $state['cursor']);
        $removed = $batch['removed'] || $removed;
        $retained = $batch['retained'] || $retained;
        $state['cursor'] = $batch['cursor'];
        $done = $batch['done'];
      } else {
        $done = true;
      }
    }
    if ($done) {
      delete_transient($state_key);
    } else {
      set_transient($state_key, $state, DAY_IN_SECONDS);
    }

    $messages = [];
    if ($removed) {
      $messages[] = __('Didit verification results were deleted from this site and from Didit.', 'didit-verify');
    }
    if ($retained) {
      $messages[] = __('Didit did not confirm the deletion of some verifications (check the API key and the connection to Didit). Run this erasure again to finish deleting them.', 'didit-verify');
    }
    return [
      'items_removed' => $removed,
      'items_retained' => $retained,
      'messages' => $messages,
      'done' => $done,
    ];
  }

  /** The Didit session IDs the user's account points to, current and earlier. */
  private function user_didit_session_ids(int $user_id): array
  {
    $ids = [];
    foreach (['_didit_session_id', '_didit_pending_session_id', '_didit_confirmed_session_id', '_didit_kyb_pending_session_id', '_didit_kyb_session_id'] as $key) {
      $ids[] = (string) get_user_meta($user_id, $key, true);
    }
    foreach (['_didit_workflow_sessions', '_didit_placement_sessions', '_didit_approved_workflows'] as $key) {
      $map = get_user_meta($user_id, $key, true);
      foreach (is_array($map) ? $map : [] as $id) {
        $ids[] = (string) $id;
      }
    }
    $waiting = get_user_meta($user_id, Didit_Verify_Placements::WAITING_META, true);
    $ids[] = is_array($waiting) ? (string) ($waiting['session'] ?? '') : '';
    return array_values(array_unique(array_filter($ids, [$this, 'valid_session_id'])));
  }

  /** Every user meta key this plugin wrote for the user (all start with _didit). */
  private function didit_user_meta_keys(int $user_id): array
  {
    global $wpdb;
    $keys = [
      '_didit_confirmed_session_id', '_didit_pending_session_id', '_didit_verified', '_didit_session_id', '_didit_status',
      '_didit_verified_at', Didit_Verify_Report::META, '_didit_approved_workflows', '_didit_workflow_sessions', '_didit_placement_sessions',
      '_didit_kyb_pending_session_id', '_didit_kyb_session_id', '_didit_kyb_status', '_didit_kyb_verified_at', '_didit_kyb_report',
      Didit_Verify_Placements::WAITING_META, Didit_Verify_Sign_In::LEGACY_META, Didit_Verify_Sign_In::link_meta_key(),
    ];
    if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_col')) {
      // Keys of other versions are collected by prefix. Sign-in links are kept per site on
      // multisite: only this site's link (listed above) is erased here, never another
      // site's, which the request did not cover.
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off lookup for a privacy erasure.
      $found = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s",
        $user_id,
        $wpdb->esc_like('_didit') . '%'
      ));
      foreach (is_array($found) ? $found : [] as $key) {
        if (0 !== strpos((string) $key, '_didit_auth_link_')) {
          $keys[] = $key;
        }
      }
    }
    return array_values(array_unique(array_filter($keys)));
  }

  /**
   * Remove the Didit results stored on an order, and the plugin's notes on it, after
   * Didit confirms it deleted the order's sessions, screenings and contact checks.
   *
   * @return array{removed: bool, retained: bool}
   */
  private function erase_order_results($order): array
  {
    $order_id = (int) $order->get_id();
    $result = ['removed' => false, 'retained' => false];
    // A screening still queued would send the billing name to Didit and store a new
    // result after this erasure, so it is cancelled first.
    Didit_Verify_Actions::cancel_screening($order_id);
    // Deleted at Didit before the order's lock is taken (the calls can be slow); IDs a
    // check in flight adds meanwhile are deleted under the lock below.
    if (Didit_Verify_Api::delete_sessions(Didit_Verify_Actions::didit_ids($order))) {
      $result['retained'] = true;
      return $result;
    }
    $sessions = [];
    // Under the order's lock, which screenings, contact checks and confirmations take to
    // write their result: one finishing now either lands before this and is erased, or
    // after it and finds its request gone.
    $work = function () use ($order_id, $order, &$result, &$sessions) {
      $order = Didit_Verify_Actions::fresh_order($order_id) ?: $order;
      if (Didit_Verify_Api::delete_sessions(Didit_Verify_Actions::didit_ids($order))) {
        $result['retained'] = true;
        return;
      }
      $sessions = [(string) $order->get_meta('_didit_session_id'), (string) $order->get_meta('_didit_confirmed_session_id')];
      $result['removed'] = $this->erase_order_meta($order);
    };
    if (null === Didit_Verify_Lock::with(Didit_Verify_Actions::order_lock($order_id), function () use ($work) {
      $work();
      return true;
    }, null, 200)) {
      // Erasure is not skipped because a writer holds the lock for long.
      $work();
    }
    foreach (array_unique(array_filter($sessions)) as $session_id) {
      $record = $this->stored_session($session_id);
      if (is_array($record)) {
        $this->delete_session_record($session_id, $record);
        $result['removed'] = true;
      }
    }
    return $result;
  }

  /** Called with the order lock held. */
  private function erase_order_meta($order): bool
  {
    $removed = false;
    $keys = ['_didit_session_id', '_didit_session_url', '_didit_status', '_didit_confirmed_session_id', '_didit_verified_at', Didit_Verify_Report::META,
      '_didit_aml', '_didit_aml_requested', '_didit_aml_runs', '_didit_aml_request_ids', '_didit_hold_reasons', Didit_Verify_Actions::hold_key('identity'), Didit_Verify_Actions::hold_key('aml'),
      '_didit_held', '_didit_held_from', '_didit_hold_released', '_didit_reminder', '_didit_reminder_count'];
    foreach (['phone', 'email'] as $channel) {
      foreach (['status', 'verified_hash', 'sent_hash', 'request_ids', 'in_flight'] as $suffix) {
        $keys[] = '_didit_' . $channel . '_' . $suffix;
      }
    }
    // WooCommerce orders list their meta, which also catches keys of other versions.
    if (method_exists($order, 'get_meta_data')) {
      foreach ($order->get_meta_data() as $meta) {
        $key = is_object($meta) ? (string) ($meta->key ?? '') : '';
        if (0 === strpos($key, '_didit')) {
          $keys[] = $key;
        }
      }
    }
    foreach (array_unique($keys) as $key) {
      $value = $order->get_meta($key);
      if ('' !== $value && null !== $value && [] !== $value) {
        $order->delete_meta_data($key);
        $removed = true;
      }
    }
    if ($removed) {
      $order->save();
    }
    if (method_exists('Didit_Verify_Actions', 'delete_result_notes')) {
      $removed = Didit_Verify_Actions::delete_result_notes((int) $order->get_id()) > 0 || $removed;
    }
    return $removed;
  }

  /**
   * Delete the stored sessions bound to the user or to one of the orders, including
   * superseded attempts that no pointer leads to any more. One call reads one batch,
   * from $cursor on, so an eraser page does bounded work on a large store.
   *
   * @return array{removed: bool, retained: bool, cursor: string, done: bool}
   */
  private function erase_session_records(int $user_id, array $order_ids, string $cursor = ''): array
  {
    global $wpdb;
    $result = ['removed' => false, 'retained' => false, 'cursor' => $cursor, 'done' => true];
    if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_results')) {
      return $result;
    }
    $limit = 500;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the session records live in options under a hashed name.
    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name ASC LIMIT {$limit}",
      $wpdb->esc_like('didit_bound_') . '%',
      $cursor
    ));
    $rows = is_array($rows) ? $rows : [];
    foreach ($rows as $row) {
      $name = (string) $row->option_name;
      $result['cursor'] = $name;
      $record = maybe_unserialize($row->option_value);
      if (!is_array($record)) {
        continue;
      }
      $mine = ($user_id && ((int) ($record['user_id'] ?? 0) === $user_id || (int) ($record['consumed_user_id'] ?? 0) === $user_id))
        || ($order_ids && (in_array((int) ($record['order_id'] ?? 0), $order_ids, true) || in_array((int) ($record['consumed_order_id'] ?? 0), $order_ids, true)));
      if ($mine) {
        // Records since 0.4.0 keep their session ID: Didit deletes the session first.
        // Older records are reached through the account's and orders' IDs deleted above.
        $session_id = (string) ($record['session_id'] ?? '');
        if ('' !== $session_id && !Didit_Verify_Api::delete_session($session_id)) {
          $result['retained'] = true;
          continue;
        }
        // The option name carries the session ID's hash: it names the session's lock and
        // selects only this session's pointers.
        $session_hash = substr($name, strlen('didit_bound_'));
        $erase = function () use ($name, $record, $session_hash) {
          delete_option($name);
          $this->forget_visitor_pointers($record, $session_hash);
          return true;
        };
        if (null === Didit_Verify_Lock::with($this->session_lock_for_hash($session_hash), $erase, null, 200)) {
          $erase();
        }
        $result['removed'] = true;
      }
    }
    $result['done'] = count($rows) < $limit;
    return $result;
  }

  /** Under the session's lock, so a confirmation in flight cannot write the record back. */
  private function delete_session_record(string $session_id, array $record)
  {
    $erase = function () use ($session_id, $record) {
      delete_option($this->session_key($session_id));
      $this->forget_visitor_pointers($record, hash('sha256', $session_id));
      return true;
    };
    if (null === Didit_Verify_Lock::with($this->session_lock($session_id), $erase, null, 200)) {
      $erase();
    }
  }

  /**
   * Drop the browser's pointers and approvals that lead to an erased session, identified
   * by the SHA-256 of its ID. Pointers of the same browser to other sessions (another
   * customer on a shared computer, for example) are kept.
   */
  private function forget_visitor_pointers(array $record, string $session_hash)
  {
    $owner = (string) ($record['owner'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $owner) || '' === $session_hash) {
      return;
    }
    $erased = function ($id) use ($session_hash) {
      return is_string($id) && '' !== $id && hash_equals($session_hash, hash('sha256', $id));
    };
    foreach ([$this->resume_key($owner), $this->registration_key($owner), $this->checkout_key($owner)] as $key) {
      if ($erased(get_option($key, ''))) {
        delete_option($key);
      }
    }
    $map = get_option('didit_approved_' . $owner, []);
    if (is_array($map) && $map) {
      $kept = array_filter($map, function ($id) use ($erased) { return !$erased($id); });
      if ($kept === $map) {
        return;
      }
      if ($kept) {
        update_option('didit_approved_' . $owner, $kept, false);
      } else {
        delete_option('didit_approved_' . $owner);
      }
    }
  }

  /** Every check's result on the user's profile, for admins who can edit the user. */
  public function user_profile_report($user)
  {
    if (!current_user_can('edit_user', $user->ID)) {
      return;
    }
    // The verification report is for site managers; the self-service sign-in controls
    // (link / unlink, nonce-protected) are for anyone who may edit this profile.
    if (!current_user_can('list_users')) {
      Didit_Verify_Sign_In::render_profile_link($user);
      return;
    }
    $session_id = (string) get_user_meta($user->ID, '_didit_confirmed_session_id', true);
    $kyb_session = (string) get_user_meta($user->ID, '_didit_kyb_session_id', true);
    echo '<h2>' . esc_html__('Didit verification', 'didit-verify') . '</h2>';
    echo '<table class="form-table" role="presentation"><tr><th>' . esc_html__('Identity', 'didit-verify') . '</th><td>';
    echo $this->admin_status_badge($this->confirmed_user_status($user->ID)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper.
    if ($session_id) {
      echo Didit_Verify_Report::render(get_user_meta($user->ID, Didit_Verify_Report::META, true), $session_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper.
    }
    echo '</td></tr>';
    if ($kyb_session || get_option('didit_business_enabled', false)) {
      echo '<tr><th>' . esc_html__('Business (KYB)', 'didit-verify') . '</th><td>';
      echo $this->admin_status_badge((string) get_user_meta($user->ID, '_didit_kyb_status', true)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper.
      if ($kyb_session) {
        echo Didit_Verify_Report::render(get_user_meta($user->ID, '_didit_kyb_report', true), $kyb_session); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper.
      }
      echo '</td></tr>';
    }
    echo '</table>';
    Didit_Verify_Sign_In::render_profile_link($user);
  }


  public function wc_post_purchase_box_echo($order_id)
  {
    $order = wc_get_order($order_id);
    if ($order) {
      echo $this->wc_render_post_purchase_box($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
    }
  }

  public function wc_block_confirmation_box($block_content)
  {
    global $wp;
    $order = wc_get_order(absint($wp->query_vars['order-received'] ?? 0));
    if (!$order) {
      return $block_content;
    }
    return $block_content . $this->wc_render_post_purchase_box($order);
  }

  private function customer_can_access_order($order): bool
  {
    $url_key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- capability check, not a state change.
    if ($url_key && hash_equals($order->get_order_key(), $url_key)) {
      return true;
    }
    $customer_id = $order->get_customer_id();
    return $customer_id && get_current_user_id() === $customer_id;
  }

  private function wc_render_post_purchase_box($order): string
  {
    static $rendered = false;
    if (
      $rendered
      || !$this->customer_can_access_order($order)
      || in_array($order->get_status(), ['cancelled', 'refunded', 'failed'], true)
      || !$this->wc_order_requires_verification($order)
    ) {
      return '';
    }
    $rendered = true;

    $status = (string) $this->confirmed_order_status($order);

    if ('Approved' === $status) {
      return sprintf(
        '<div id="didit-wc-verify" class="didit-verify-wrap" style="margin:1.5em 0; padding:1em; border:1px solid #41D97F; border-radius:6px;">
          <h3 style="margin-top:0;">%s</h3>
          <p style="color:#41D97F; font-weight:500; margin:0;">%s</p>
        </div>',
        esc_html($this->wc_box_title()),
        esc_html__('Your identity has been verified. Thank you!', 'didit-verify')
      );
    }

    if ('In Review' === $status) {
      return sprintf(
        '<div id="didit-wc-verify" class="didit-verify-wrap" style="margin:1.5em 0; padding:1em; border:1px solid #F59E0B; border-radius:6px;">
          <h3 style="margin-top:0;">%s</h3>
          <p style="color:#F59E0B; font-weight:500; margin:0;">%s</p>
        </div>',
        esc_html($this->wc_box_title()),
        esc_html__('Your verification is being reviewed. No further action is needed.', 'didit-verify')
      );
    }

    $intro = 'Declined' === $status
      ? __('Your previous verification attempt was declined. Please try again.', 'didit-verify')
      : $this->wc_post_purchase_text();

    $this->enqueue_sdk_assets();
    $is_embedded = ('embedded' === get_option('didit_display_mode', 'modal'));
    $button_attrs = $this->button_attributes($is_embedded);
    $btn_text = $this->btn_text();
    $btn_success = $this->btn_success_text();

    return sprintf(
      '<div id="didit-wc-verify" class="didit-verify-wrap" style="margin:1.5em 0; padding:1em; border:1px solid #ddd; border-radius:6px;">
        <h3 style="margin-top:0;">%s</h3>
        <p class="didit-verification-description">%s</p>
        <button type="button" class="didit-verify-btn" data-text="%s" data-success="%s" data-order-id="%d" data-order-key="%s"%s>%s</button>
        %s
      </div>',
      esc_html($this->wc_box_title()),
      esc_html($intro),
      esc_attr($btn_text),
      esc_attr($btn_success),
      absint($order->get_id()),
      esc_attr($order->get_order_key()),
      $button_attrs,
      esc_html($btn_text),
      $is_embedded ? '<div class="didit-embed-container" id="didit-wc-embed"></div>' : ''
    );
  }

  public function wc_mark_order_pending_verification($order)
  {
    $order = $order instanceof WC_Order ? $order : wc_get_order($order);
    if (
      !$order || 'after_purchase' !== $this->wc_mode() || $order->get_meta('_didit_requires_verification')
      || !$this->wc_order_requires_verification($order)
    ) {
      return;
    }
    $order->update_meta_data('_didit_requires_verification', 'yes');
    if (get_option('didit_wc_hold', false)) {
      Didit_Verify_Actions::add_hold_reason($order, 'identity');
    }
    // A draft can still be refused by WooCommerce or the gateway: its reminder waits.
    $draft = $order->has_status('checkout-draft');
    if ($draft) {
      $order->update_meta_data('_didit_reminder', Didit_Verify_Actions::WAITS);
    }
    $order->save();
    if (!$draft) {
      $this->wc_schedule_reminder($order->get_id());
    }
  }

  /** A draft order was placed: the reminder it waited for is scheduled, once. */
  public function wc_remind_when_placed($order_id, $from = '', $to = '', $order = null)
  {
    if (Didit_Verify_Actions::claim_when_placed((int) $order_id, (string) $to, '_didit_reminder')) {
      $this->wc_schedule_reminder((int) $order_id);
    }
  }

  /**
   * Records the identity reason when a fulfillment transition (processing or completed)
   * happens before approval; Didit_Verify_Actions::enforce_holds() then holds the order for
   * every outstanding reason (identity and AML). It is also hooked on its own, so AML holds
   * apply without after-purchase verification. Only the "Release Didit hold" order action
   * sets `_didit_hold_released`: a payment or any other automatic status change is never
   * taken as the merchant's override.
   */
  public function wc_maybe_hold_order($order_id, $from, $to, $order)
  {
    // Under the order's lock, like every other writer of Didit's hold reasons.
    $work = function () use ($order_id, $from, $to, $order) {
      if (
        in_array($to, ['processing', 'completed'], true)
        && get_option('didit_wc_hold', false) && 'after_purchase' === $this->wc_mode()
        && $order->get_meta('_didit_requires_verification')
        && 'Approved' !== $this->confirmed_order_status($order)
      ) {
        // Refused once the store released Didit's hold on the order.
        if (Didit_Verify_Actions::add_hold_reason($order, 'identity')) {
          $order->save();
        }
      } elseif ('Approved' === $this->confirmed_order_status($order) && in_array('identity', Didit_Verify_Actions::hold_reasons($order), true)) {
        Didit_Verify_Actions::remove_hold_reason($order, 'identity');
        $order->save();
      }
      Didit_Verify_Actions::enforce_holds($order_id, $from, $to, $order);
      return true;
    };
    // A lock that stays busy must not skip the hold: it is then applied without it.
    if (!Didit_Verify_Lock::with(Didit_Verify_Actions::order_lock((int) $order_id), $work, false, 200)) {
      $work();
    }
  }

  public function wc_email_verification_link($order, $sent_to_admin, $plain_text, $email)
  {
    if (
      $sent_to_admin || 'after_purchase' !== $this->wc_mode()
      || !$order->get_meta('_didit_requires_verification')
      || in_array($this->confirmed_order_status($order), ['Approved', 'In Review'], true)
    ) {
      return;
    }

    $url = $this->wc_order_verification_url($order);

    if ($plain_text) {
      printf(
        "\n%s\n%s\n\n",
        esc_html__('Please verify your identity to complete your order:', 'didit-verify'),
        esc_url($url)
      );
      return;
    }

    printf(
      '<p style="margin:16px 0;"><strong>%s</strong><br />%s <a href="%s">%s</a></p>',
      esc_html__('Identity verification required', 'didit-verify'),
      esc_html__('Please verify your identity to complete your order:', 'didit-verify'),
      esc_url($url),
      esc_html__('Verify your identity', 'didit-verify')
    );
  }

  private function wc_schedule_reminder($order_id)
  {
    if (!get_option('didit_wc_reminders', false)) {
      return;
    }
    $interval = max(1, (int) get_option('didit_wc_reminder_interval', 3));
    $timestamp = time() + $interval * DAY_IN_SECONDS;

    if (function_exists('as_schedule_single_action')) {
      as_schedule_single_action($timestamp, 'didit_wc_verification_reminder', [$order_id], 'didit-verify');
    } else {
      wp_schedule_single_event($timestamp, 'didit_wc_verification_reminder', [$order_id]);
    }
  }

  public function wc_send_verification_reminder($order_id)
  {
    $order = wc_get_order($order_id);
    if (
      !$order || 'after_purchase' !== $this->wc_mode() || !get_option('didit_wc_reminders', false)
      || !$order->get_meta('_didit_requires_verification')
      || in_array($this->confirmed_order_status($order), ['Approved', 'Declined', 'In Review'], true)
      || in_array($order->get_status(), ['checkout-draft', 'cancelled', 'refunded', 'failed'], true)
    ) {
      return;
    }

    $count = (int) $order->get_meta('_didit_reminder_count');
    $max = max(1, (int) get_option('didit_wc_reminder_max', 3));
    $to = $order->get_billing_email();
    if ($count >= $max || !$to) {
      return;
    }

    $subject = sprintf(
      /* translators: %s: order number. */
      __('Action required: verify your identity for order #%s', 'didit-verify'),
      $order->get_order_number()
    );
    $body = sprintf(
      '<p>%s</p><p><a href="%s">%s</a></p>',
      esc_html__('Your order is waiting for identity verification. It only takes a couple of minutes.', 'didit-verify'),
      esc_url($this->wc_order_verification_url($order)),
      esc_html__('Verify your identity now', 'didit-verify')
    );

    $mailer = WC()->mailer();
    $mailer->send($to, $subject, $mailer->wrap_message($subject, $body));

    $order->update_meta_data('_didit_reminder_count', $count + 1);
    Didit_Verify_Actions::add_result_note($order, sprintf(
      /* translators: 1: reminder number, 2: max reminders, 3: recipient email. */
      __('Didit: verification reminder %1$d of %2$d sent to %3$s.', 'didit-verify'),
      $count + 1,
      $max,
      $to
    ));
    $order->save();

    if ($count + 1 < $max) {
      $this->wc_schedule_reminder($order_id);
    }
  }

  /* ── Block-based checkout (WooCommerce 8.3+) ── */

  public function wc_block_checkout_field($block_content)
  {
    if ('checkout' !== $this->wc_mode() || !$this->wc_cart_requires_verification()) {
      return $block_content;
    }

    $this->enqueue_sdk_assets();
    $is_embedded = ('embedded' === get_option('didit_display_mode', 'modal'));
    $button_attrs = $this->button_attributes($is_embedded);
    $btn_text = $this->btn_text();
    $btn_success = $this->btn_success_text();
    $approved = $this->visitor_checkout_approval();

    ob_start();
    ?>
    <div id="didit-wc-verify" class="didit-verify-wrap didit-wc-verification">
      <h3 style="margin-top:0;"><?php echo esc_html($this->wc_box_title()); ?></h3>
      <p class="didit-verification-description">
        <?php echo esc_html($this->wc_checkout_text()); ?>
      </p>
      <?php echo $this->checkout_button($btn_text, $btn_success, $button_attrs, $approved); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in checkout_button(). ?>
      <?php if ($is_embedded): ?>
        <div class="didit-embed-container" id="didit-wc-embed"></div>
      <?php endif; ?>
    </div>
    <?php
    $verification_html = ob_get_clean();

    return $verification_html . $block_content;
  }

  private function wc_block_requires_verification($order): bool
  {
    if ('checkout' !== $this->wc_mode()) {
      return false;
    }
    if (is_object($order) && method_exists($order, 'get_meta') && 'Approved' === $this->confirmed_order_status($order)) {
      // A delivery can be waiting for the order save to finish.
      $record = $this->fresh_session((string) $order->get_meta('_didit_session_id'));
      if (!is_array($record) || (int) ($record['order_id'] ?? 0) !== (int) $order->get_id()
        || 'Approved' === ($record['status'] ?? '')) {
        return false;
      }
    }
    if (is_object($order) && method_exists($order, 'get_items')) {
      $items = $order->get_items();
      if (!empty($items)) {
        return $this->wc_order_requires_verification($order);
      }
    }
    return $this->wc_cart_requires_verification();
  }

  private function wc_block_throw_verification_required()
  {
    $message = __('Please complete identity verification before placing your order.', 'didit-verify');
    if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
      throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
        'didit_verification_required',
        $message,
        403
      );
    }
    throw new \RuntimeException($message, 403);
  }

  public function wc_block_validate_checkout($order, $request = null)
  {
    $this->block_session_id = '';
    if (!$this->wc_block_requires_verification($order)) {
      return;
    }

    $extensions = null;
    if (is_object($request) && method_exists($request, 'get_param')) {
      $extensions = $request->get_param('extensions');
    }
    if (!is_array($extensions) && is_object($request) && method_exists($request, 'get_json_params')) {
      $json = $request->get_json_params();
      if (is_array($json)) {
        $extensions = $json['extensions'] ?? null;
      }
    }
    if (!is_array($extensions) && is_array($request)) {
      $extensions = $request['extensions'] ?? null;
    }

    $submitted = is_array($extensions) ? ($extensions['didit-verify']['sessionId'] ?? '') : '';
    $session_id = $this->approved_checkout_session($submitted, $order);

    if ('' === $session_id) {
      $this->wc_block_throw_verification_required();
    }

    $this->block_session_id = sanitize_text_field($session_id);
  }

  /**
   * The order-pay page runs none of the checkout hooks, so a draft order goes through them
   * here. An error notice stops the payment. Orders in any other status are left alone:
   * they passed checkout or were created by the shop.
   */
  public function wc_validate_order_pay($order)
  {
    if (!$order->has_status('checkout-draft')) {
      return;
    }
    if ('after_purchase' === $this->wc_mode()) {
      $this->wc_mark_order_pending_verification($order);
      return;
    }
    if (!$this->wc_block_requires_verification($order)) {
      return;
    }
    // A shopper who already verified in this browser is not asked again.
    $session_id = $this->approved_checkout_session('', $order);
    if ('' === $session_id || !$this->attach_checkout_session($order, $session_id)) {
      wc_add_notice(
        __('Please complete identity verification before placing your order.', 'didit-verify'),
        'error'
      );
    }
  }

  /** The draft order this order-pay page asks to verify, once WooCommerce refused to show its payment. */
  private $unverified_pay_order = null;

  /** While WooCommerce renders the order-pay page, a draft order is payable once it is verified. */
  public function wc_guard_order_pay_page()
  {
    add_filter('woocommerce_order_needs_payment', [$this, 'wc_draft_needs_payment'], 10, 2);
    add_filter('woocommerce_add_error', [$this, 'wc_order_pay_message']);
    add_action('after_woocommerce_pay', [$this, 'wc_order_pay_box'], 5);
  }

  /** What to do instead of WooCommerce's "cannot be paid for", for an order that verifying makes payable. */
  public function wc_order_pay_message($message)
  {
    return $this->unverified_pay_order
      ? __('Please complete identity verification before placing your order.', 'didit-verify')
      : $message;
  }

  /** The verification button under that message. Once approved it opens the order's payment form. */
  public function wc_order_pay_box()
  {
    $order = $this->unverified_pay_order;
    $this->unverified_pay_order = null;
    if (!$order) {
      return;
    }
    $this->enqueue_sdk_assets();
    $is_embedded = ('embedded' === get_option('didit_display_mode', 'modal'));
    $attrs = $this->button_attributes($is_embedded) . sprintf(
      ' data-order-id="%d" data-order-key="%s" data-continue="%s"',
      absint($order->get_id()),
      esc_attr($order->get_order_key()),
      esc_url($order->get_checkout_payment_url())
    );
    ?>
    <div id="didit-wc-verify" class="didit-verify-wrap didit-wc-verification">
      <h3 style="margin-top:0;"><?php echo esc_html($this->wc_box_title()); ?></h3>
      <p class="didit-verification-description"><?php echo esc_html($this->wc_checkout_text()); ?></p>
      <?php echo $this->checkout_button($this->btn_text(), $this->btn_success_text(), $attrs, ''); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in checkout_button(). ?>
      <?php if ($is_embedded): ?>
        <div class="didit-embed-container" id="didit-wc-embed"></div>
      <?php endif; ?>
    </div>
    <?php
  }

  /** This browser's checkout approval, after asking Didit once about a session still open here. */
  private function refreshed_checkout_approval($order): string
  {
    static $asked = [];
    $session_id = $this->visitor_checkout_session();
    $record = '' !== $session_id ? $this->stored_session($session_id) : false;
    if (is_array($record) && $this->status_is_open((string) ($record['status'] ?? '')) && empty($asked[$session_id])) {
      // The stored status moves with a webhook or the browser's return, and both can be lost.
      $asked[$session_id] = true;
      $this->approved_checkout_session('', $order);
    }
    return $this->visitor_checkout_approval($order);
  }

  /** WooCommerce shows neither the payment form nor the gateway's receipt page when this is false. */
  public function wc_draft_needs_payment($needs_payment, $order)
  {
    if (!$needs_payment || !$order->has_status('checkout-draft')) {
      return $needs_payment;
    }
    // The form posts to wc_validate_order_pay(), the receipt page to the gateway.
    $is_form = isset($_GET['pay_for_order']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects the page WooCommerce renders.
    if ('after_purchase' === $this->wc_mode()) {
      return $is_form || $order->get_meta('_didit_requires_verification') || !$this->wc_order_requires_verification($order);
    }
    if (!$this->wc_block_requires_verification($order) || ($is_form && '' !== $this->refreshed_checkout_approval($order))) {
      return true;
    }
    if ((int) $order->get_id() === absint($GLOBALS['wp']->query_vars['order-pay'] ?? 0) && $this->can_verify_to_pay($order)) {
      $this->unverified_pay_order = $order;
    }
    return false;
  }

  public function wc_block_save_order_meta($order)
  {
    $session_id = $this->block_session_id;
    $this->block_session_id = '';
    if ('' === $session_id) {
      if ($this->wc_block_requires_verification($order)) {
        $this->wc_block_throw_verification_required();
      }
      return;
    }
    if (!$this->attach_checkout_session($order, $session_id) && !$this->stored_order_is_approved($order->get_id(), $session_id)) {
      $this->wc_block_throw_verification_required();
    }
  }
}

Didit_Verify::init();
