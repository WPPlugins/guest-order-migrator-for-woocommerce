<?php

/**
 * Plugin Name: Guest Order Migrator for WooCommerce
 * Plugin URI: https://www.polyplugins.com/contact/
 * Description: Give your customers the ability to import their WooCommerce guest orders into their account.
 * Version: 1.0.1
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

// To-Do
// Add notice after install that asks if they need plugin support to call us. Also ask for reviews
// Add admin panel to handle manually migrating them also add in support notice
// Add Swal

class Guest_Order_Migrator_For_WooCommerce
{
  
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

    // Handle the migration of guest orders via AJAX
    add_action('wp_ajax_migrate_guest_orders', array($this, 'migrate_guest_orders'));

    // Declare HPOS support
    add_action('before_woocommerce_init', array($this, 'declare_hpos_support'));

    // Add translation support
    add_action('init', array($this, 'load_textdomain'));
  }
  
  /**
   * Enqueue
   *
   * @return void
   */
  public function enqueue()
  {
    if (is_account_page() && is_wc_endpoint_url('orders')) {
      wp_enqueue_style('account-orders-polyplugins', plugins_url('/css/public/account-orders.css', __FILE__), array(), filemtime(plugin_dir_path(dirname(__FILE__)) . dirname(plugin_basename(__FILE__))  . '/css/public/account-orders.css'));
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
   * Display notice on the orders page if there are guest orders  
   *
   * @return void
   */
  public function display_guest_order_notice()
  {
    if (!is_user_logged_in()) {
      return;
    }

    $current_user = wp_get_current_user();
    $user_email   = $current_user->user_email;
    $orders       = $this->get_guest_orders_by_email($user_email);

    // If there are guest orders, show the notice
    if (!empty($orders)) {
      $associated_text = __('You have guest orders that are not associated with your account.', 'guest-order-migrator-for-woocommerce');
      $migrate_text    = __('Migrate Now', 'guest-order-migrator-for-woocommerce');
      $this->notice($associated_text . ' <a href="#" id="migrate-guest-orders">' . $migrate_text . '</a>');
    }
  }

  /**
   * Handle the migration of guest orders via AJAX
   *
   * @return void
   */
  public function migrate_guest_orders()
  {
    // Ensure it's a valid request with nonce verification
    check_ajax_referer('guest-order-migrator-nonce', 'nonce');

    $current_user = wp_get_current_user();
    $user_id      = $current_user->ID;

    if (!$user_id) {
      $this->send_error(__('Invalid user.', 'guest-order-migrator-for-woocommerce'));
    }

    $get_user   = get_userdata($user_id);
    $user_email = $get_user->user_email;
    $orders     = $this->get_guest_orders_by_email($user_email);

    // If there are orders, update them
    if (!empty($orders)) {
      foreach ($orders as $order) {
        if (is_a($order, 'WC_Order')) {
          $order->set_customer_id($user_id);
          $order->save();
        }
      }

      $this->send_success(__('Your guest orders have been successfully migrated to your account.', 'guest-order-migrator-for-woocommerce'));
    } else {
      $this->send_error(__('No guest orders found to migrate.', 'guest-order-migrator-for-woocommerce'));
    }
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
   * Load plugin text domain for translations
   */
  public function load_textdomain() {
    load_plugin_textdomain('guest-order-migrator-for-woocommerce', false, dirname(plugin_basename(__FILE__)) . '/languages/');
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
