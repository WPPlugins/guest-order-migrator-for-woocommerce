=== Guest Order Migrator for WooCommerce ===
Contributors: polyplugins
Tags: woocommerce, guest orders, order migration, customer accounts 
Requires at least: 6.5
Tested up to: 7.2
Stable tag: 1.1.1
Requires PHP: 7.4
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Allow customers to link previous guest orders to their WooCommerce accounts for a better account experience and continuity of their order history.


== Description ==

This plugin is now deprecated since WooCommerce [added similar functionionality into WooCommerce 11+](https://woocommerce.com/document/the-my-account-page/customer-email-confirmation/).

The Guest Order Migrator for WooCommerce plugin provides logged-in customers with the ability to migrate any past guest orders associated with their email into their WooCommerce account. This feature is beneficial for both customers and store owners, ensuring that all order histories are easily accessible in one place.

Key Features:

* Automated Guest Order Detection: Finds any past guest orders made with the customer's email address.
* Simple Migration Process: Adds a migration link to the orders page in the customer account.
* AJAX-Powered Migration: Provides a smooth, responsive experience.
* WooCommerce High-Performance Order Storage (HPOS) Compatibility: Fully compatible with HPOS.


== Installation ==

1. Backup WordPress
1. Upload the plugin files to the `/wp-content/plugins/` directory, or install the plugin through the WordPress plugins screen directly.
1. Activate the plugin through the 'Plugins' screen in WordPress


== Screenshots ==

1. Order Migration Notice


== Changelog ==

= 1.1.1 =
* Added: Handling for if an account email is changed.

= 1.1.0 =
* Added: Admin notice on WooCommerce 11.0+ asking to deactivate this plugin as it is now deprecated since it's already built into new versions
* Added: Email confirmation link before guest orders can be linked similar to how latest Woo update handles it

= 1.0.1 =
* Added: Translations
* Added: Additional commenting
* Removed: Error logging that wasn't needed.

= 1.0.0 =
* Initial Release

