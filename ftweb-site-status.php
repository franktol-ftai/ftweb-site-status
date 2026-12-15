<?php
/**
 * Plugin Name:       FTWeb Site Status
 * Description:       Alleen-lezen statusrapport voor het FTWeb onderhoudsoverzicht (updates, builder, hosting, PHP, beveiliging). Op ftweb.nl in te schakelen als centrale hub met dashboard en domeinoverzicht.
 * Version:           1.8.1
 * Author:            FT Webdiensten
 * Author URI:        https://ftweb.nl
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       ftweb-site-status
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FTWS_VERSION', '1.8.1' );
define( 'FTWS_FILE', __FILE__ );
define( 'FTWS_DIR', plugin_dir_path( __FILE__ ) );
define( 'FTWS_URL', plugin_dir_url( __FILE__ ) );
define( 'FTWS_NS', 'ftweb-status/v1' );

require_once FTWS_DIR . 'includes/class-ftws-util.php';
require_once FTWS_DIR . 'includes/class-ftws-agent.php';

/*
 * De overige klassen (hub, domeinen, uptime, klanten, rapporten enz.) worden pas geladen als ze
 * nodig zijn. Op klantsites is dat meestal nooit, zodat de plugin daar zo weinig mogelijk geheugen gebruikt.
 */
spl_autoload_register(
	function ( $class ) {
		if ( 0 !== strpos( $class, 'FTWS_' ) ) {
			return;
		}
		$file = FTWS_DIR . 'includes/class-ftws-' . strtolower( str_replace( '_', '-', substr( $class, 5 ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

/** Is dit de hub (dashboard.ftweb.nl)? Zonder de hubklasse te laden. */
function ftws_is_hub() {
	return (bool) get_option( 'ftweb_status_hub_enabled' );
}

register_activation_hook( __FILE__, array( 'FTWS_Admin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'FTWS_Admin', 'deactivate' ) );
register_uninstall_hook( __FILE__, array( 'FTWS_Admin', 'uninstall' ) );

/*
 * Automatische updates vanuit GitHub (releases van franktol-ftai/ftweb-site-status).
 * Bij een privé-repo: zet in wp-config.php define( 'FTWS_GITHUB_TOKEN', '...' ); met een
 * fine-grained token dat alleen leesrechten (Contents: read) op deze ene repo heeft.
 */
// Alleen in het beheer, bij WP-cron (automatische updates) en WP-CLI; bij gewone bezoeken is hij niet nodig.
if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	require_once FTWS_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';
	$ftws_updater = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
		'https://github.com/franktol-ftai/ftweb-site-status/',
		__FILE__,
		'ftweb-site-status'
	);
	$ftws_updater->getVcsApi()->enableReleaseAssets( '/ftweb-site-status\.zip/' );
	if ( defined( 'FTWS_GITHUB_TOKEN' ) && FTWS_GITHUB_TOKEN ) {
		$ftws_updater->setAuthentication( FTWS_GITHUB_TOKEN );
	}
}

FTWS_Agent::init();
FTWS_Agent::watch_memory();
if ( ftws_is_hub() ) {
	FTWS_Hub::init();
	FTWS_Domains::init();
	FTWS_Uptime::init();
	FTWS_CRM::init();
	FTWS_Front::init();
	FTWS_PageSpeed::init();
	FTWS_Report::init();
	FTWS_Editor::init();
}
if ( is_admin() ) {
	FTWS_Admin::init();
}
