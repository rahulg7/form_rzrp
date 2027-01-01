<?php
/**
 * Plugin Name: Custom Form RZR Application
 * Description: Configurable visa application forms with Razorpay payments, application tracking, and administration.
 * Version: 1.0.4
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: YOUTOTECH
 * Author URI:  https://www.youtotech.com
 * Text Domain: custom-form-rzr-application
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CVA_VERSION', '1.0.4');
define('CVA_FILE', __FILE__);
define('CVA_DIR', plugin_dir_path(__FILE__));
define('CVA_URL', plugin_dir_url(__FILE__));

require_once CVA_DIR . 'includes/class-cva-plugin.php';

register_activation_hook(__FILE__, array('CVA_Plugin', 'activate'));
add_action('plugins_loaded', array('CVA_Plugin', 'instance'));
