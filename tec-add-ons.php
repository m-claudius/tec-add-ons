<?php
/**
 * Plugin Name: TEC add ons
 * Plugin URI:  https://github.com/m-claudius/tec-add-ons
 * Description: Zusätze für The Events Calendar: Filterleiste, „Hervorgehobene Veranstaltung“ zuerst, Anzeige der Preisangabe, Newsletter (Cron/Test/Logs), Community-Events (Frontend-Einreichung, Moderation, Nutzer ↔ Quelle), Info-Screen-PDF.
 * Version: 1.9.5
 * Author: Matthias Clausen
 * Author URI: https://github.com/m-claudius
 * Requires at least: 6.1
 * Tested up to: 6.8
 * Requires PHP: 7.4
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tec-add-ons
 * Update URI: false
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'TEC_ADDONS_VERSION', '1.9.5' );
define( 'TEC_ADDONS_DIR', plugin_dir_path( __FILE__ ) );
define( 'TEC_ADDONS_URL', plugin_dir_url( __FILE__ ) );

// Mailing helpers (must load BEFORE class-mailing.php facade)
require_once TEC_ADDONS_DIR . 'includes/mailing/class-schedule.php';
require_once TEC_ADDONS_DIR . 'includes/mailing/class-sources.php';
require_once TEC_ADDONS_DIR . 'includes/mailing/class-renderer.php';
require_once TEC_ADDONS_DIR . 'includes/mailing/class-sender.php';

// Community helpers (must load BEFORE class-community.php facade)
require_once TEC_ADDONS_DIR . 'includes/community/class-sources.php';
require_once TEC_ADDONS_DIR . 'includes/community/class-mapping.php';
require_once TEC_ADDONS_DIR . 'includes/community/class-mailer.php';
require_once TEC_ADDONS_DIR . 'includes/community/class-form.php';

// Info-Screen helpers (must load BEFORE class-infoscreen.php facade)
require_once TEC_ADDONS_DIR . 'includes/infoscreen/class-query.php';
require_once TEC_ADDONS_DIR . 'includes/infoscreen/class-renderer.php';
require_once TEC_ADDONS_DIR . 'includes/infoscreen/class-pdf.php';
require_once TEC_ADDONS_DIR . 'includes/infoscreen/class-image.php';

require_once TEC_ADDONS_DIR . 'includes/class-admin.php';
require_once TEC_ADDONS_DIR . 'includes/class-featured-first.php';
require_once TEC_ADDONS_DIR . 'includes/class-filter-bar.php';
require_once TEC_ADDONS_DIR . 'includes/class-cost-display.php';
require_once TEC_ADDONS_DIR . 'includes/class-mailing.php';
require_once TEC_ADDONS_DIR . 'includes/class-subscribe.php';
require_once TEC_ADDONS_DIR . 'includes/class-stats.php';
require_once TEC_ADDONS_DIR . 'includes/class-community.php'; // NEU
require_once TEC_ADDONS_DIR . 'includes/class-infoscreen.php';

register_activation_hook( __FILE__, function() {
	\TEC_Addons\Subscribe::maybe_install_tables();
	\TEC_Addons\Mailing::maybe_install_log_table();
	\TEC_Addons\Mailing::maybe_schedule_cron();
	\TEC_Addons\Community::maybe_install_tables(); // NEU
	\TEC_Addons\Infoscreen::activate();
});

register_deactivation_hook( __FILE__, function() {
	\TEC_Addons\Mailing::clear_cron();
	\TEC_Addons\Infoscreen::deactivate();
});

add_action( 'plugins_loaded', function() {
	\TEC_Addons\Admin::init();
	\TEC_Addons\Featured_First::init();
	\TEC_Addons\Filter_Bar::init();
	\TEC_Addons\Cost_Display::init();
	\TEC_Addons\Mailing::init();
	\TEC_Addons\Subscribe::init();
	\TEC_Addons\Stats::init();
	\TEC_Addons\Community::init(); // NEU
	\TEC_Addons\Infoscreen::init();
	\TEC_Addons\Subscribe::maybe_install_tables();
	\TEC_Addons\Mailing::maybe_install_log_table();
	\TEC_Addons\Community::maybe_install_tables(); // sicherheitshalber
});
