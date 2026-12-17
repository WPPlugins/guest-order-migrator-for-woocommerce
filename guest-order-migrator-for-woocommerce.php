<?php

/**
 * Plugin Name: Guest Order Migrator for WooCommerce
 * Plugin URI: https://www.polyplugins.com/contact/
 * Description: Give your customers the ability to import their WooCommerce guest orders into their account.
 * Version: 1.1.1
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Poly Plugins
 * Author URI: https://www.polyplugins.com
 * Requires Plugins: woocommerce
 * Text Domain: guest-order-migrator-for-woocommerce
 * License: GPL3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */

namespace PolyPlugins;

if (!defined('ABSPATH')) exit;

class Guest_Order_Migrator_For_WooCommerce
{
  
  /**
   * User meta key for the confirmed account email.
   *
   * @var string
   */
  const CONFIRMED_EMAIL_META = '_gomfw_confirmed_email';

  /**
   * User meta key for the confirmation token hash.
   *
   * @var string
   */
  const TOKEN_HASH_META = '_gomfw_confirm_token_hash';

  /**
   * User meta key for the confirmation token expiry.
   *
   * @var string
   */
  const TOKEN_EXPIRES_META = '_gomfw_confirm_expires';

  /**
   * User meta key for the last confirmation email send time.
   *
   * @var string
   */
  const TOKEN_SENT_META = '_gomfw_confirm_sent';

  /**
   * User meta key for the email address the confirmation link was sent to.
   *
   * @var string
   */
  const TOKEN_EMAIL_META = '_gomfw_confirm_email';

  /**
   * How long a confirmation link stays valid.
   *
   * @var int
   */
  const TOKEN_TTL = DAY_IN_SECONDS;

  /**
   * How long a customer must wait before requesting another link.
   *
   * @var int
   */
  const RESEND_WAIT = MINUTE_IN_SECONDS;

  /**
   * Confirmation page state for the current request.
   *
   * @var array
   */
  private $confirmation_state = array();

  /**
   * Whether this request is a confirmation link visit.
   *
   * Set on template_redirect so later hooks do not read the query string again.
   *
   * @var bool
   */
  private $viewing_confirmation = false;
  
  /**
   * Init
   *
   * @return void
   */
  public function init()
  {
    // Enqueue scripts
    add_action('wp_enqueue_scripts', array($this, 'enqueue'));

    // Display the notice on the orders page
    add_action('woocommerce_account_orders_endpoint', array($this, 'display_guest_order_notice'));

    // Show a success notice after email confirmation
    add_action('woocommerce_before_account_navigation', array($this, 'maybe_show_confirmed_notice'));
    add_action('woocommerce_before_customer_login_form', array($this, 'maybe_show_confirmed_notice'));

    // Send a confirmation email from My Account > Orders
    add_action('wp_ajax_gomfw_send_confirmation', array($this, 'send_confirmation'));

    // Keep the old migrate endpoint from linking orders without a confirmed email
    add_action('wp_ajax_migrate_guest_orders', array($this, 'migrate_guest_orders'));

    // Handle confirmation link requests and password submits
    add_action('template_redirect', array($this, 'handle_confirmation_request'));

    // A pending link only proves the address it was sent to.
    add_action('profile_update', array($this, 'invalidate_token_on_email_change'), 10, 2);

    // Show the confirmation form on the My Account page
    add_filter('the_content', array($this, 'replace_confirmation_content'), 20);

    // Tell store owners to deactivate this plugin when WooCommerce already handles linking
    add_action('admin_notices', array($this, 'maybe_show_woocommerce_11_notice'));

    // Declare HPOS support
    add_action('before_woocommerce_init', array($this, 'declare_hpos_support'));
  }
  
  /**
   * Enqueue
   *
   * @return void
   */
  public function enqueue()
  {
    if ($this->woocommerce_handles_guest_linking()) {
      return;
    }

    $on_orders_page      = is_account_page() && is_wc_endpoint_url('orders');
    $on_confirmation_page = is_account_page() && $this->is_confirmation_request();

    if ($on_orders_page || $on_confirmation_page) {
      wp_enqueue_style('account-orders-polyplugins', plugins_url('/css/public/account-orders.css', __FILE__), array(), filemtime(plugin_dir_path(dirname(__FILE__)) . dirname(plugin_basename(__FILE__))  . '/css/public/account-orders.css'));
    }

    if ($on_orders_page) {
      wp_enqueue_script('account-orders-polyplugins', plugins_url('/js/public/account-orders.js', __FILE__), array('jquery', 'wp-i18n'), filemtime(plugin_dir_path(dirname(__FILE__)) . dirname(plugin_basename(__FILE__))  . '/js/public/account-orders.js'), true);
      wp_localize_script(
        'account-orders-polyplugins',
        'account_orders_object',
        array(
          'ajax_url' => admin_url('admin-ajax.php'),
          'nonce'    => wp_create_nonce('guest-order-migrator-nonce'),
        )
      );
      wp_set_script_translations('account-orders-polyplugins', 'guest-order-migrator-for-woocommerce', plugin_dir_path(__FILE__) . '/languages/');
    }
  }

  /**
   * Display notice on the orders page.
   *
   * Unconfirmed emails always see the prompt so the page does not reveal whether guest orders exist.
   *
   * @return void
   */
  public function display_guest_order_notice()
  {
    if ($this->woocommerce_handles_guest_linking() || !is_user_logged_in()) {
      return;
    }

    $user = wp_get_current_user();

    if (!$this->is_email_confirmed($user)) {
      $confirm_text = __('Confirm your email address to link any past guest orders to this account.', 'guest-order-migrator-for-woocommerce');
      $button_text  = __('Confirm email address', 'guest-order-migrator-for-woocommerce');
      $this->notice($confirm_text . ' <a href="#" id="confirm-guest-order-email">' . $button_text . '</a>');
      return;
    }

    // Once the email is confirmed, matching guest orders are linked automatically.
    $this->link_guest_orders($user);
  }

  /**
   * Ajax callback that emails a confirmation link.
   *
   * @return void
   */
  public function send_confirmation()
  {
    check_ajax_referer('guest-order-migrator-nonce', 'nonce');

    if ($this->woocommerce_handles_guest_linking()) {
      $this->send_error(__('WooCommerce already handles guest order linking. Please deactivate Guest Order Migrator for WooCommerce.', 'guest-order-migrator-for-woocommerce'));
    }

    $user = wp_get_current_user();

    if (!$user || !$user->ID) {
      $this->send_error(__('Invalid user.', 'guest-order-migrator-for-woocommerce'));
    }

    if ($this->is_email_confirmed($user)) {
      $this->send_error(__('This email address is already confirmed.', 'guest-order-migrator-for-woocommerce'));
    }

    $last_sent = (int) get_user_meta($user->ID, self::TOKEN_SENT_META, true);
    $expires   = (int) get_user_meta($user->ID, self::TOKEN_EXPIRES_META, true);

    // Keep the current link active if they ask again too soon.
    if ($last_sent && (time() - $last_sent) < self::RESEND_WAIT && $expires > time()) {
      $this->send_error(__('Please wait a minute before requesting another confirmation email.', 'guest-order-migrator-for-woocommerce'));
    }

    $token = bin2hex(random_bytes(32));

    update_user_meta($user->ID, self::TOKEN_HASH_META, $this->hash_token($token));
    update_user_meta($user->ID, self::TOKEN_EXPIRES_META, time() + self::TOKEN_TTL);
    update_user_meta($user->ID, self::TOKEN_SENT_META, time());
    update_user_meta($user->ID, self::TOKEN_EMAIL_META, $user->user_email);

    if (!$this->send_confirmation_email($user, $token)) {
      $this->send_error(__('The confirmation email could not be sent. Please try again.', 'guest-order-migrator-for-woocommerce'));
    }

    $this->send_success(__('Check your inbox for a confirmation link. You will also need to enter your account password.', 'guest-order-migrator-for-woocommerce'));
  }

  /**
   * Handle the old migrate request. Orders are linked after email confirmation now.
   *
   * @return void
   */
  public function migrate_guest_orders()
  {
    // Ensure it's a valid request with nonce verification
    check_ajax_referer('guest-order-migrator-nonce', 'nonce');

    if ($this->woocommerce_handles_guest_linking()) {
      $this->send_error(__('WooCommerce already handles guest order linking. Please deactivate Guest Order Migrator for WooCommerce.', 'guest-order-migrator-for-woocommerce'));
    }

    $user = wp_get_current_user();

    if (!$user || !$user->ID) {
      $this->send_error(__('Invalid user.', 'guest-order-migrator-for-woocommerce'));
    }

    if (!$this->is_email_confirmed($user)) {
      $this->send_error(__('Confirm your email address before guest orders can be linked.', 'guest-order-migrator-for-woocommerce'));
    }

    $linked = $this->link_guest_orders($user);

    if ($linked) {
      $this->send_success(__('Your guest orders have been successfully migrated to your account.', 'guest-order-migrator-for-woocommerce'));
    } else {
      $this->send_error(__('No guest orders found to migrate.', 'guest-order-migrator-for-woocommerce'));
    }
  }

  /**
   * Handle a confirmation link visit or password submit.
   *
   * @return void
   */
  public function handle_confirmation_request()
  {
    if ($this->woocommerce_handles_guest_linking() || !function_exists('wc_get_page_permalink')) {
      return;
    }

    // The email token is the secret. It is checked before any account change.
    if (!isset($_GET['gomfw_confirm'], $_GET['gomfw_user'])) {
      return;
    }

    $this->viewing_confirmation = true;

    $user_id   = absint(wp_unslash($_GET['gomfw_user']));
    $token     = sanitize_text_field(wp_unslash($_GET['gomfw_confirm']));
    $user      = $user_id ? get_userdata($user_id) : false;
    $submitted = isset($_POST['gomfw_confirm_email']) && '1' === sanitize_text_field(wp_unslash($_POST['gomfw_confirm_email']));

    if (!$user || !$this->token_is_valid($user, $token)) {
      if ($user && $this->is_email_confirmed($user) && !$submitted) {
        wp_safe_redirect(wc_get_page_permalink('myaccount'));
        exit;
      }

      $this->confirmation_state = array(
        'status'  => 'invalid',
        'message' => __('This confirmation link is invalid or has expired. Return to My account > Orders and request a new link.', 'guest-order-migrator-for-woocommerce'),
      );
      return;
    }

    if (is_user_logged_in() && get_current_user_id() !== (int) $user->ID) {
      $this->confirmation_state = array(
        'status'  => 'wrong_account',
        'message' => __('You are signed in to a different account. Please log out and open the link again.', 'guest-order-migrator-for-woocommerce'),
      );
      return;
    }

    if ($this->is_email_confirmed($user) && !$submitted) {
      wp_safe_redirect(wc_get_page_permalink('myaccount'));
      exit;
    }

    if ($submitted) {
      $nonce = isset($_POST['gomfw_confirm_nonce']) ? sanitize_text_field(wp_unslash($_POST['gomfw_confirm_nonce'])) : '';

      // Reject the submit before the password is read when the form nonce is missing or forged.
      if (!wp_verify_nonce($nonce, 'gomfw_confirm_email')) {
        $this->confirmation_state = array(
          'status'  => 'form',
          'user_id' => (int) $user->ID,
          'token'   => $token,
          'message' => __('Authentication failed.', 'guest-order-migrator-for-woocommerce'),
        );
        return;
      }

      $this->process_confirmation_password($user, $token);
      return;
    }

    $this->confirmation_state = array(
      'status'  => 'form',
      'user_id' => (int) $user->ID,
      'token'   => $token,
      'message' => '',
    );
  }

  /**
   * Confirm the email after the customer enters their account password.
   *
   * @param  \WP_User $user  Account that owns the confirmation link.
   * @param  string   $token Confirmation token from the link.
   * @return void
   */
  private function process_confirmation_password($user, $token)
  {
    $nonce = isset($_POST['gomfw_confirm_nonce']) ? sanitize_text_field(wp_unslash($_POST['gomfw_confirm_nonce'])) : '';

    if (!wp_verify_nonce($nonce, 'gomfw_confirm_email')) {
      $this->confirmation_state = array(
        'status'  => 'form',
        'user_id' => (int) $user->ID,
        'token'   => $token,
        'message' => __('Authentication failed.', 'guest-order-migrator-for-woocommerce'),
      );
      return;
    }

    $password = '';
    $sanitized_password = '';

    if (isset($_POST['gomfw_password']) && is_string($_POST['gomfw_password'])) {
      $password = filter_var(wp_unslash($_POST['gomfw_password']), FILTER_UNSAFE_RAW);
      $sanitized_password = sanitize_text_field($password);
    }

    // sanitize_text_field() strips tags, encoded characters, and extra spacing. Reject those instead of treating them as the wrong password.
    if (!is_string($password) || $password !== $sanitized_password) {
      $this->confirmation_state = array(
        'status'  => 'form',
        'user_id' => (int) $user->ID,
        'token'   => $token,
        'message' => __('The password contains invalid characters.', 'guest-order-migrator-for-woocommerce'),
      );
      return;
    }

    if ('' === $sanitized_password || !wp_check_password($sanitized_password, $user->user_pass, $user->ID)) {
      $this->confirmation_state = array(
        'status'  => 'form',
        'user_id' => (int) $user->ID,
        'token'   => $token,
        'message' => __('The password you entered is incorrect.', 'guest-order-migrator-for-woocommerce'),
      );
      return;
    }

    update_user_meta($user->ID, self::CONFIRMED_EMAIL_META, $user->user_email);
    $this->clear_confirmation_token($user->ID);

    $this->link_guest_orders($user);

    $redirect_url = wc_get_account_endpoint_url('orders');

    if (!is_user_logged_in()) {
      $redirect_url = wc_get_page_permalink('myaccount');
    }

    $redirect = add_query_arg(
      array(
        'gomfw_confirmed' => '1',
        'gomfw_notice'    => wp_create_nonce('gomfw_confirmed_notice'),
      ),
      $redirect_url
    );

    wp_safe_redirect($redirect);
    exit;
  }

  /**
   * Show a success notice after the email address is confirmed.
   *
   * @return void
   */
  public function maybe_show_confirmed_notice()
  {
    if ($this->woocommerce_handles_guest_linking()) {
      return;
    }

    $confirmed = isset($_GET['gomfw_confirmed']) ? sanitize_text_field(wp_unslash($_GET['gomfw_confirmed'])) : '';

    if ('1' !== $confirmed) {
      return;
    }

    $nonce = isset($_GET['gomfw_notice']) ? sanitize_text_field(wp_unslash($_GET['gomfw_notice'])) : '';

    // The flag only prints a notice, but it has to match the nonce issued at confirmation.
    if (!wp_verify_nonce($nonce, 'gomfw_confirmed_notice')) {
      return;
    }

    wc_print_notice(__('Your email address has been confirmed. Matching guest orders are now linked to your account.', 'guest-order-migrator-for-woocommerce'), 'success');
  }

  /**
   * Replace My Account content with the confirmation screen.
   *
   * @param  string $content Page content.
   * @return string
   */
  public function replace_confirmation_content($content)
  {
    if (!is_account_page() || !is_main_query() || !$this->is_confirmation_request()) {
      return $content;
    }

    ob_start();
    $this->render_confirmation_page();
    return ob_get_clean();
  }

  /**
   * Show the confirmation form or an error for the current link.
   *
   * @return void
   */
  private function render_confirmation_page()
  {
    $status  = isset($this->confirmation_state['status']) ? $this->confirmation_state['status'] : 'invalid';
    $message = isset($this->confirmation_state['message']) ? $this->confirmation_state['message'] : '';
    $orders_url = wc_get_account_endpoint_url('orders');

    echo '<div class="guest-order-migrator-confirm">';
    echo '<h2>' . esc_html__('Confirm email address', 'guest-order-migrator-for-woocommerce') . '</h2>';

    if ('form' !== $status) {
      if ($message) {
        echo '<div class="woocommerce-error" role="alert">' . esc_html($message) . '</div>';
      }

      echo '<p><a href="' . esc_url($orders_url) . '">' . esc_html__('Return to My account > Orders', 'guest-order-migrator-for-woocommerce') . '</a></p>';
      echo '</div>';
      return;
    }

    if ($message) {
      echo '<div class="woocommerce-error" role="alert">' . esc_html($message) . '</div>';
    }

    echo '<p>' . esc_html__('Enter your account password to confirm this email address. Opening the link alone does not confirm it.', 'guest-order-migrator-for-woocommerce') . '</p>';
    echo '<form method="post" class="woocommerce-form">';
    wp_nonce_field('gomfw_confirm_email', 'gomfw_confirm_nonce');
    echo '<input type="hidden" name="gomfw_confirm_email" value="1" />';
    echo '<p class="form-row">';
    echo '<label for="gomfw_password">' . esc_html__('Password', 'guest-order-migrator-for-woocommerce') . '&nbsp;<span class="required">*</span></label>';
    echo '<input type="password" class="woocommerce-Input input-text" name="gomfw_password" id="gomfw_password" autocomplete="current-password" required />';
    echo '</p>';
    echo '<p class="form-row">';
    echo '<button type="submit" class="woocommerce-Button button">' . esc_html__('Confirm email address', 'guest-order-migrator-for-woocommerce') . '</button>';
    echo '</p>';
    echo '</form>';
    echo '</div>';
  }

  /**
   * Tell store owners to deactivate this plugin on WooCommerce 11.0 or newer.
   *
   * @return void
   */
  public function maybe_show_woocommerce_11_notice()
  {
    if (!$this->woocommerce_handles_guest_linking() || !current_user_can('activate_plugins')) {
      return;
    }

    $plugins_url = admin_url('plugins.php');
    $docs_url    = 'https://woocommerce.com/document/the-my-account-page/customer-email-confirmation/';
    ?>
    <div class="notice notice-error">
      <p>
        <?php
        echo wp_kses(
          sprintf(
            /* translators: 1: plugins page URL, 2: WooCommerce documentation URL */
            __('WooCommerce 11.0 includes guest order linking. Please <a href="%1$s">deactivate Guest Order Migrator for WooCommerce</a>. <a href="%2$s" target="_blank" rel="noopener noreferrer">Learn more.</a>', 'guest-order-migrator-for-woocommerce'),
            esc_url($plugins_url),
            esc_url($docs_url)
          ),
          array(
            'a' => array(
              'href'   => true,
              'target' => true,
              'rel'    => true,
            ),
          )
        );
        ?>
      </p>
    </div>
    <?php
  }
  
  /**
   * Declare HPOS support
   *
   * @return void
   */
  public function declare_hpos_support()
  {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
      \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
  }

  /**
   * Whether WooCommerce 11.0 or newer already handles email confirmation and guest order linking.
   *
   * @return bool
   */
  private function woocommerce_handles_guest_linking()
  {
    return defined('WC_VERSION') && version_compare(WC_VERSION, '11.0', '>=');
  }

  /**
   * Whether the current account email has been confirmed.
   *
   * A later email change requires a new confirmation.
   *
   * @param  \WP_User $user Account user.
   * @return bool
   */
  private function is_email_confirmed($user)
  {
    if (!$user || !$user->ID) {
      return false;
    }

    $confirmed = (string) get_user_meta($user->ID, self::CONFIRMED_EMAIL_META, true);

    return '' !== $confirmed && strtolower($confirmed) === strtolower($user->user_email);
  }

  /**
   * Whether this request is a confirmation link visit.
   *
   * @return bool
   */
  private function is_confirmation_request()
  {
    return $this->viewing_confirmation;
  }

  /**
   * Hash a confirmation token for storage.
   *
   * @param  string $token Raw token from the email link.
   * @return string
   */
  private function hash_token($token)
  {
    return hash_hmac('sha256', $token, wp_salt('auth'));
  }

  /**
   * Whether the confirmation token matches and has not expired.
   *
   * @param  \WP_User $user  Account user.
   * @param  string   $token Raw token from the email link.
   * @return bool
   */
  private function token_is_valid($user, $token)
  {
    if (!$user || !$user->ID || '' === $token) {
      return false;
    }

    $stored     = (string) get_user_meta($user->ID, self::TOKEN_HASH_META, true);
    $expires    = (int) get_user_meta($user->ID, self::TOKEN_EXPIRES_META, true);
    $issued_for = (string) get_user_meta($user->ID, self::TOKEN_EMAIL_META, true);

    if ('' === $stored || '' === $issued_for || $expires < time()) {
      return false;
    }

    // The link was proof of the inbox it was sent to, not whatever address the account has now.
    if (strtolower($issued_for) !== strtolower($user->user_email)) {
      return false;
    }

    return hash_equals($stored, $this->hash_token($token));
  }

  /**
   * Drop a pending confirmation link when the account email changes.
   *
   * WooCommerce lets a customer change their email without proving they own the new address.
   * The old link must not confirm that new address.
   *
   * @param int           $user_id       Updated account ID.
   * @param \WP_User|null $old_user_data Account data from before this update.
   * @return void
   */
  public function invalidate_token_on_email_change($user_id, $old_user_data = null)
  {
    if (!$old_user_data instanceof \WP_User) {
      return;
    }

    $user = get_userdata($user_id);

    if (!$user || strtolower($user->user_email) === strtolower($old_user_data->user_email)) {
      return;
    }

    $this->clear_confirmation_token($user_id);
  }

  /**
   * Remove a pending confirmation link.
   *
   * @param int $user_id Account user ID.
   * @return void
   */
  private function clear_confirmation_token($user_id)
  {
    delete_user_meta($user_id, self::TOKEN_HASH_META);
    delete_user_meta($user_id, self::TOKEN_EXPIRES_META);
    delete_user_meta($user_id, self::TOKEN_SENT_META);
    delete_user_meta($user_id, self::TOKEN_EMAIL_META);
  }

  /**
   * Send the confirmation email.
   *
   * @param  \WP_User $user  Account user.
   * @param  string   $token Raw confirmation token.
   * @return bool
   */
  private function send_confirmation_email($user, $token)
  {
    $confirm_url = add_query_arg(
      array(
        'gomfw_confirm' => $token,
        'gomfw_user'    => (int) $user->ID,
      ),
      wc_get_page_permalink('myaccount')
    );

    $subject = sprintf(
      /* translators: %s: site name */
      __('[%s] Confirm your email address', 'guest-order-migrator-for-woocommerce'),
      wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
    );

    $message  = __('Please confirm that you own this email address so past guest orders can be linked to your account.', 'guest-order-migrator-for-woocommerce') . "\n\n";
    $message .= __('Confirm your email address:', 'guest-order-migrator-for-woocommerce') . "\n" . $confirm_url . "\n\n";
    $message .= __('This link expires in 24 hours. Opening the link is not enough. You will also need to enter your account password.', 'guest-order-migrator-for-woocommerce');

    return wp_mail($user->user_email, $subject, $message);
  }

  /**
   * Link guest orders that match the confirmed account email.
   *
   * @param  \WP_User $user Account user.
   * @return int Number of orders linked.
   */
  private function link_guest_orders($user)
  {
    $orders = $this->get_guest_orders_by_email($user->user_email);
    $linked = 0;

    if (empty($orders)) {
      return 0;
    }

    foreach ($orders as $order) {
      if (is_a($order, 'WC_Order')) {
        $order->set_customer_id($user->ID);
        $order->save();
        $linked++;
      }
    }

    return $linked;
  }
  
  /**
   * Get guest orders by email
   *
   * @param  string $email  The users email
   * @return object $orders The order object
   */
  private function get_guest_orders_by_email($email)
  {
    $args = array(
      'billing_email' => $email,
      'customer' => 0,
      'limit' => -1
    );

    $orders = wc_get_orders($args);

    if (!$orders) {
      return;
    }

    return $orders;
  }
  
  /**
   * Display a notice to customers
   *
   * @param  string $message The message
   * @param  string $type    The type of notice
   * @return void
   */
  private function notice($message, $type = 'message')
  {
    $allowed_html = array(
      'a' => array(
        'href' => true,
        'id'   => true,
      ),
    );
    ?>
    <div class="woocommerce-notices-wrapper guest-order-migrator-notices">
      <div class="woocommerce-<?php echo esc_attr($type); ?>" role="alert" tabindex="-1">
        <?php echo wp_kses($message, $allowed_html); ?>
      </div>
    </div>
    <?php
  }
  
  /**
   * Send success json
   *
   * @param  string $message The message to send
   * @param  int    $code    The status code
   * @return void
   */
  private function send_success($message, $code = 200) {
    $message = $message ? sanitize_text_field($message) : "Success";
    $code    = is_numeric($code) ? (int) $code : 200;

    wp_send_json_success(array(
      'message' => sanitize_text_field($message),
      'status' => $code
    ), $code);
  }
  
  /**
   * Send error json
   *
   * @param  mixed $message
   * @param  mixed $code
   * @return void
   */
  private function send_error($message, $code = 400) {
    $message = $message ? sanitize_text_field($message) : "Error";
    $code    = is_numeric($code) ? (int) $code : 400;

    wp_send_json_error(array(
      'message' => sanitize_text_field($message),
      'status' => $code
    ), $code);
  }

}

$guest_order_migrator_for_woocommerce = new Guest_Order_Migrator_For_WooCommerce();
$guest_order_migrator_for_woocommerce->init();
