<?php
/**
 * Plugin Name:       MC Events + Room Bookings
 * Plugin URI:        https://github.com/brentjude/mc-events-room-bookings
 * Description:       Hourly room bookings and event tickets, paid by manual transfer and confirmed by hand.
 * Version:           0.7.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Modern Chameleon
 * Author URI:        https://modernchameleon.com
 * License:           GPL-2.0-or-later
 * Text Domain:       mcerb
 */

defined('ABSPATH') || exit;

define('MCERB_VERSION', '0.7.1');
define('MCERB_FILE', __FILE__);
define('MCERB_DIR', plugin_dir_path(__FILE__));
define('MCERB_URL', plugin_dir_url(__FILE__));

require_once MCERB_DIR . 'includes/class-availability.php';
require_once MCERB_DIR . 'includes/class-schema.php';
require_once MCERB_DIR . 'includes/class-settings.php';
require_once MCERB_DIR . 'includes/class-rooms.php';
require_once MCERB_DIR . 'includes/class-bookings.php';
require_once MCERB_DIR . 'includes/class-units.php';
require_once MCERB_DIR . 'includes/class-events.php';
require_once MCERB_DIR . 'includes/class-blocks.php';
require_once MCERB_DIR . 'includes/class-events-front.php';
require_once MCERB_DIR . 'includes/class-emails.php';
require_once MCERB_DIR . 'includes/class-receipts.php';
require_once MCERB_DIR . 'includes/class-rest.php';
require_once MCERB_DIR . 'includes/class-frontend.php';
require_once MCERB_DIR . 'includes/class-admin.php';
require_once MCERB_DIR . 'includes/class-account.php';
require_once MCERB_DIR . 'includes/class-promos.php';

register_activation_hook(__FILE__, ['MCERB_Schema', 'activate']);

add_action('plugins_loaded', function () {
    MCERB_Schema::maybe_upgrade();
    MCERB_Settings::init();
    MCERB_Rooms::init();
    MCERB_Events::init();
    MCERB_Blocks::init();
    MCERB_Events_Front::init();
    MCERB_Emails::init();
    MCERB_Rest::init();
    MCERB_Frontend::init();
    MCERB_Admin::init();
    MCERB_Account::init();
    MCERB_Promos::init();
});

add_action('elementor/widgets/register', function ($widgets) {
    require_once MCERB_DIR . 'includes/elementor/class-widget-booking.php';
    $widgets->register(new MCERB_Widget_Booking());
    $widgets->register(new MCERB_Widget_Account());
    require_once MCERB_DIR . 'includes/elementor/class-widget-events.php';
    $widgets->register(new MCERB_Widget_Next_Event());
    $widgets->register(new MCERB_Widget_Events());
    $widgets->register(new MCERB_Widget_Tickets());
});
