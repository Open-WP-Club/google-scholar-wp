<?php

/**
 * Plugin Name: Google Scholar Profile Display
 * Tested up to: 7.1.4
 * Plugin URI: https://openwpclub.com/
 * Description: Displays Google Scholar profile information using shortcode [scholar_profile]
 * Version: 1.9.0
 * Author: OpenWPClub.com
 * Author URI: https://openwpclub.com/
 * License: GPL v2 or later
 * Text Domain: google-scholar-wp
 * Domain Path: /languages
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants
define( 'WP_SCHOLAR_VERSION', '1.9.0' );
define( 'WP_SCHOLAR_PLUGIN_FILE', __FILE__ );
define( 'WP_SCHOLAR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WP_SCHOLAR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WP_SCHOLAR_MAX_CONSECUTIVE_FAILURES', 5 );

require_once WP_SCHOLAR_PLUGIN_DIR . 'includes/functions.php';

spl_autoload_register( 'wp_scholar_autoload' );

add_action( 'plugins_loaded', 'wp_scholar_init' );
add_action( 'admin_enqueue_scripts', 'wp_scholar_enqueue_admin_styles' );
add_action( 'admin_notices', 'wp_scholar_admin_notices' );
add_action( 'scholar_profile_cleanup_errors', 'wp_scholar_cleanup_errors' );
add_filter( 'plugin_row_meta', 'wp_scholar_plugin_row_meta', 10, 2 );

register_activation_hook( __FILE__, 'wp_scholar_activate' );
register_deactivation_hook( __FILE__, 'wp_scholar_deactivate' );
register_uninstall_hook( __FILE__, 'wp_scholar_uninstall' );
