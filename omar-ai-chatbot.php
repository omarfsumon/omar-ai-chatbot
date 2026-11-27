<?php
/**
 * Plugin Name:       Omar AI Chatbot
 * Plugin URI:        https://example.com/omar-ai-chatbot
 * Description:       A professional, extensible AI chatbot plugin for WordPress powered by the WordPress REST API.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            Omar
 * Author URI:        https://example.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       omar-ai-chatbot
 * Domain Path:       /languages
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin version.
 */
define( 'OAC_VERSION', '1.0.0' );

/**
 * Main plugin file path.
 */
define( 'OAC_PLUGIN_FILE', __FILE__ );

/**
 * Plugin directory path (with trailing slash).
 */
define( 'OAC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Plugin directory URL (with trailing slash).
 */
define( 'OAC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Plugin basename.
 */
define( 'OAC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Minimum supported PHP version.
 */
define( 'OAC_MIN_PHP_VERSION', '8.1' );

/**
 * Minimum supported WordPress version.
 */
define( 'OAC_MIN_WP_VERSION', '6.0' );

// Load core plugin classes.
require_once OAC_PLUGIN_DIR . 'includes/class-oac-security.php';
require_once OAC_PLUGIN_DIR . 'includes/class-oac-settings.php';
require_once OAC_PLUGIN_DIR . 'includes/providers/interface-oac-provider.php';
require_once OAC_PLUGIN_DIR . 'includes/providers/class-oac-openai-provider.php';
require_once OAC_PLUGIN_DIR . 'includes/providers/class-oac-gemini-provider.php';
require_once OAC_PLUGIN_DIR . 'includes/providers/class-oac-provider-manager.php';
require_once OAC_PLUGIN_DIR . 'includes/class-oac-faq.php';
require_once OAC_PLUGIN_DIR . 'includes/class-oac-admin.php';
require_once OAC_PLUGIN_DIR . 'includes/class-oac-api.php';
require_once OAC_PLUGIN_DIR . 'includes/class-oac-chat.php';
require_once OAC_PLUGIN_DIR . 'includes/class-oac-plugin.php';

// Register activation and deactivation hooks.
register_activation_hook( OAC_PLUGIN_FILE, array( 'OAC_Plugin', 'activate' ) );
register_deactivation_hook( OAC_PLUGIN_FILE, array( 'OAC_Plugin', 'deactivate' ) );

/**
 * Initialize the Omar AI Chatbot plugin.
 *
 * @return OAC_Plugin
 */
function oac_run_plugin(): OAC_Plugin {
	return OAC_Plugin::get_instance();
}

add_action( 'plugins_loaded', 'oac_run_plugin' );
