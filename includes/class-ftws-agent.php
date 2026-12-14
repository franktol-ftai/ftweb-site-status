<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agent: draait op elke site en levert een alleen-lezen rapport via de REST API.
 */
class FTWS_Agent {

	const OPT_KEY        = 'ftweb_status_key';
	const OPT_LAST_LOGIN = 'ftweb_status_last_login';
	const OPT_MEM        = 'ftweb_status_mem';

	/** Builders: map van plugin-map of themanaam naar label. */
	const BUILDER_PLUGINS = array(
		'oxygen'                     => 'Oxygen',
		'breakdance'                 => 'Breakdance',
		'elementor'                  => 'Elementor',
		'divi-builder'               => 'Divi',
		'js_composer'                => 'WPBakery',
		'beaver-builder-lite-version' => 'Beaver Builder',
		'bb-plugin'                  => 'Beaver Builder',
		'siteorigin-panels'          => 'SiteOrigin',
		'kadence-blocks'             => 'Kadence Blocks',
		'brizy'                      => 'Brizy',
		'thrive-visual-editor'       => 'Thrive Architect',
	);

	const BUILDER_THEMES = array(
		'divi'   => 'Divi',
		'extra'  => 'Divi',
		'bricks' => 'Bricks',
		'avada'  => 'Avada',
		'enfold' => 'Enfold',
	);

	const SMTP_PLUGINS = array(
		'wp-mail-smtp'   => 'WP Mail SMTP',
		'fluent-smtp'    => 'FluentSMTP',
		'post-smtp'      => 'Post SMTP',
		'easy-wp-smtp'   => 'Easy WP SMTP',
		'mailin'         => 'Brevo',
		'wp-ses'         => 'WP Offload SES',
		'smtp-mailer'    => 'SMTP Mailer',
		'gosmtp'         => 'GoSMTP',
		'site-mailer'    => 'Site Mailer',
		'mailgun'        => 'Mailgun',
		'sendgrid-email-delivery-simplified' => 'SendGrid',
	);

	const FORM_PLUGINS = array(
		'contact-form-7'   => 'Contact Form 7',
		'gravityforms'     => 'Gravity Forms',
		'wpforms-lite'     => 'WPForms',
		'wpforms'          => 'WPForms',
		'fluentform'       => 'Fluent Forms',
		'formidable'       => 'Formidable',
		'ninja-forms'      => 'Ninja Forms',
		'forminator'       => 'Forminator',
		'everest-forms'    => 'Everest Forms',
	);

	const COOKIE_PLUGINS = array(
		'complianz-gdpr'                 => 'Complianz',
		'complianz-gdpr-premium'         => 'Complianz',
		'cookie-law-info'                => 'CookieYes',
		'cookiebot'                      => 'Cookiebot',
		'real-cookie-banner'             => 'Real Cookie Banner',
		'real-cookie-banner-pro'         => 'Real Cookie Banner',
		'cookie-notice'                  => 'Cookie Notice',
		'gdpr-cookie-compliance'         => 'GDPR Cookie Compliance',
		'borlabs-cookie'                 => 'Borlabs Cookie',
		'iubenda-cookie-law-solution'    => 'iubenda',
		'wpconsent-cookies-banner-privacy-suite' => 'WPConsent',
		'cookie-script-com'              => 'Cookie-Script',
		'uk-cookie-consent'              => 'Termly',
		'beautiful-and-responsive-cookie-consent' => 'Cookie Consent',
	);

	const TRACKING_PLUGINS = array(
		'google-site-kit'                       => 'Site Kit (Google)',
		'google-analytics-for-wordpress'        => 'MonsterInsights',
		'google-analytics-dashboard-for-wp'     => 'ExactMetrics',
		'ga-google-analytics'                   => 'GA Google Analytics',
		'duracelltomi-google-tag-manager'       => 'GTM4WP',
		'pixelyoursite'                         => 'PixelYourSite',
		'facebook-for-woocommerce'              => 'Meta voor WooCommerce',
		'official-facebook-pixel'               => 'Meta Pixel',
		'insert-headers-and-footers'            => 'WPCode (mogelijk tracking)',
		'header-footer-code-manager'            => 'HFCM (mogelijk tracking)',
		'matomo'                                => 'Matomo',
		'hotjar'                                => 'Hotjar',
	);

	/** Plugins (en mu-plugins) die beheer op afstand mogelijk maken. Sleutel = map of bestandsnaam. */
	const REMOTE_PLUGINS = array(
		'worker'                     => 'ManageWP Worker',
		'0-worker'                   => 'ManageWP Worker (loader)',
		'mainwp-child'               => 'MainWP Child',
		'mainwp-child-reports'       => 'MainWP Child Reports',
		'iwp-client'                 => 'InfiniteWP Client',
		'wpremote'                   => 'WP Remote',
		'blogvault-real-time-backup' => 'BlogVault',
		'malcare-security'           => 'MalCare',
		'wp-health'                  => 'WP Umbrella',
		'wp-umbrella'                => 'WP Umbrella',
		'cmc-client'                 => 'CMC Client',
		'wpmudev-updates'            => 'WPMU DEV Dashboard',
		'jetpack-protect'            => null, // geen beheer op afstand
		'managewp'                   => 'ManageWP',
		'godaddy-pro'                => 'GoDaddy Pro (ManageWP)',
		'ithemes-sync'               => 'iThemes Sync',
		'solid-central'              => 'Solid Central',
		'wp-time-capsule'            => 'WP Time Capsule',
		'remote-management'          => 'Remote Management',
	);

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_login', array( __CLASS__, 'track_login' ), 10, 0 );
	}

	/**
	 * Piekgeheugen van gewone paginabezoeken bijhouden (geen beheer, cron of ajax), per dag, 7 dagen.
	 * Er wordt alleen geschreven als de piek van vandaag hoger is dan wat er al staat, dus hooguit
	 * een paar keer per dag. Een geheugenfout ("Allowed memory size") wordt apart vastgelegd.
	 */
	public static function watch_memory() {
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			return;
		}
		register_shutdown_function( array( __CLASS__, 'record_memory' ) );
	}

	public static function record_memory() {
		$err = error_get_last();
		$oom = $err && E_ERROR === $err['type'] && false !== strpos( $err['message'], 'Allowed memory size' );
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'wp_convert_hr_to_bytes' ) ) {
			return;
		}
		$peak  = memory_get_peak_usage();
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$limit = $limit > 0 ? $limit : 0;
		$day   = gmdate( 'Ymd' );
		$m     = get_option( self::OPT_MEM );
		$m     = is_array( $m ) ? $m : array();
		$days  = isset( $m['days'] ) && is_array( $m['days'] ) ? $m['days'] : array();
		$today = isset( $days[ $day ] ) ? $days[ $day ] : array( 0, 0 );
		if ( ! $oom && $peak <= $today[0] ) {
			return;
		}
		$days[ $day ] = array( max( $peak, $today[0] ), $limit );
		krsort( $days );
		$m['days'] = array_slice( $days, 0, 7, true );
		if ( $oom ) {
			$m['oom']     = time();
			$m['oom_url'] = isset( $_SERVER['REQUEST_URI'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), 0, 200 ) : ''; // phpcs:ignore
		}
		update_option( self::OPT_MEM, $m, true );
	}

	/** Hoogste piek van de afgelopen 7 dagen, als deel van de limiet op dat moment. */
	public static function memory_stats() {
		$m    = get_option( self::OPT_MEM );
		$best = null;
		foreach ( is_array( $m ) && ! empty( $m['days'] ) ? $m['days'] : array() as $day => $d ) {
			$pct = $d[1] ? round( 100 * $d[0] / $d[1] ) : null;
			if ( null === $best || ( null !== $pct && $pct > $best['pct'] ) || ( null === $pct && $d[0] > $best['peak'] ) ) {
				$best = array( 'peak' => (int) $d[0], 'limit' => (int) $d[1], 'pct' => $pct, 'day' => (string) $day );
			}
		}
		return array(
			'peak_mb'  => $best ? round( $best['peak'] / 1048576, 1 ) : null,
			'limit_mb' => $best && $best['limit'] ? round( $best['limit'] / 1048576 ) : null,
			'pct'      => $best ? $best['pct'] : null,
			'oom'      => is_array( $m ) && ! empty( $m['oom'] ) ? (int) $m['oom'] : null,
			'oom_url'  => is_array( $m ) && ! empty( $m['oom_url'] ) ? $m['oom_url'] : '',
		);
	}

	public static function track_login() {
		update_option( self::OPT_LAST_LOGIN, time(), false );
	}

	public static function routes() {
		register_rest_route(
			FTWS_NS,
			'/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_report' ),
				'permission_callback' => array( __CLASS__, 'check_key' ),
			)
		);
	}

	/** Sitesleutel; wordt aangemaakt als hij nog niet bestaat. */
	public static function key() {
		$key = (string) get_option( self::OPT_KEY );
		if ( '' === $key ) {
			$key = FTWS_Util::new_key();
			update_option( self::OPT_KEY, $key, false );
		}
		return $key;
	}

	public static function check_key( WP_REST_Request $request ) {
		$given    = (string) $request->get_header( 'x-ftweb-key' );
		$expected = self::key();
		return '' !== $given && '' !== $expected && hash_equals( $expected, $given );
	}

	public static function rest_report() {
		$response = new WP_REST_Response( self::build_report(), 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		return $response;
	}

	/* ------------------------------------------------------------------ */

	public static function build_report() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';

		// WordPress throttlet dit zelf (max. elke 12 uur echt contact met wordpress.org).
		if ( function_exists( 'wp_version_check' ) ) {
			wp_version_check();
			wp_update_plugins();
			wp_update_themes();
		}

		global $wp_version, $wpdb;

		$plugins = self::plugins();
		$themes  = self::themes();

		return array(
			'plugin_version' => FTWS_VERSION,
			'generated_at'   => time(),
			'site_name'      => get_bloginfo( 'name' ),
			'home_url'       => home_url(),
			'wp_version'     => $wp_version,
			'core_update'    => self::core_update(),
			'php_version'    => PHP_VERSION,
			'db_version'     => $wpdb->db_version(),
			'multisite'      => is_multisite(),
			'environment'    => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
			'builders'       => self::builders( $plugins, $themes ),
			'hosting_guess'  => self::hosting_guess( $plugins ),
			'server'         => array(
				'hostname' => function_exists( 'gethostname' ) ? (string) @gethostname() : '', // phpcs:ignore
				'software' => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			),
			'woocommerce'    => self::plugin_version_if_active( $plugins, 'woocommerce' ),
			'mail'           => array(
				'smtp'  => self::match_list( $plugins, self::SMTP_PLUGINS ),
				'forms' => self::match_list( $plugins, self::FORM_PLUGINS ),
			),
			'security'       => self::security(),
			'privacy'        => array(
				'page'     => self::privacy_page(),
				'cookie'   => self::match_list( $plugins, self::COOKIE_PLUGINS ),
				'tracking' => self::match_list( $plugins, self::TRACKING_PLUGINS ),
			),
			'activity'       => self::activity(),
			'tech'           => self::tech(),
			'blog_public'    => (int) get_option( 'blog_public' ),
			'debug_display'  => ( defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ) ),
			'plugins'        => $plugins,
			'themes'         => $themes,
		);
	}

	private static function core_update() {
		$updates = get_core_updates();
		if ( is_array( $updates ) ) {
			foreach ( $updates as $u ) {
				if ( isset( $u->response ) && 'upgrade' === $u->response ) {
					return $u->current;
				}
			}
		}
		return null;
	}

	private static function is_own( $data, $slug ) {
		$hay = strtolower( $data['Author'] . ' ' . $data['AuthorURI'] . ' ' . $data['PluginURI'] );
		return false !== strpos( $hay, 'ftweb' ) || false !== strpos( $hay, 'ft webdiensten' ) || 0 === strpos( strtolower( $slug ), 'ftweb' );
	}

	private static function plugins() {
		$list  = array();
		$upd   = get_site_transient( 'update_plugins' );
		$autos = (array) get_site_option( 'auto_update_plugins', array() );
		$type  = function_exists( 'wp_is_auto_update_enabled_for_type' ) ? wp_is_auto_update_enabled_for_type( 'plugin' ) : false;

		foreach ( get_plugins() as $file => $p ) {
			$item = null;
			$has  = false;
			if ( is_object( $upd ) ) {
				if ( isset( $upd->response[ $file ] ) ) {
					$item = $upd->response[ $file ];
					$has  = true;
				} elseif ( isset( $upd->no_update[ $file ] ) ) {
					$item = $upd->no_update[ $file ];
				}
			}
			$auto = $type && in_array( $file, $autos, true );
			if ( $item ) {
				$auto = (bool) apply_filters( 'auto_update_plugin', $auto, $item );
			}
			$slug   = ( false !== strpos( $file, '/' ) ) ? dirname( $file ) : basename( $file, '.php' );
			$list[] = array(
				'slug'        => $slug,
				'name'        => wp_strip_all_tags( $p['Name'] ),
				'version'     => $p['Version'],
				'active'      => is_plugin_active( $file ),
				'update'      => ( $has && ! empty( $item->new_version ) ) ? $item->new_version : null,
				'requires_php' => ( $has && ! empty( $item->requires_php ) ) ? (string) $item->requires_php : '',
				'auto_update' => $auto,
				'known'       => null !== $item,
				'own'         => self::is_own( $p, $slug ),
			);
		}

		// Must-use plugins (bijv. hostingplugins), alleen ter info.
		foreach ( get_mu_plugins() as $file => $p ) {
			$list[] = array(
				'slug'        => basename( $file, '.php' ),
				'name'        => wp_strip_all_tags( $p['Name'] ) . ' (MU)',
				'version'     => $p['Version'],
				'active'      => true,
				'update'      => null,
				'auto_update' => false,
				'known'       => true,
				'own'         => false,
				'mu'          => true,
			);
		}
		return $list;
	}

	private static function themes() {
		$list  = array();
		$upd   = get_site_transient( 'update_themes' );
		$autos = (array) get_site_option( 'auto_update_themes', array() );
		$type  = function_exists( 'wp_is_auto_update_enabled_for_type' ) ? wp_is_auto_update_enabled_for_type( 'theme' ) : false;
		$ss    = get_stylesheet();
		$tpl   = get_template();

		foreach ( wp_get_themes() as $stylesheet => $t ) {
			$item = null;
			$has  = false;
			if ( is_object( $upd ) ) {
				if ( isset( $upd->response[ $stylesheet ] ) ) {
					$item = $upd->response[ $stylesheet ];
					$has  = true;
				} elseif ( isset( $upd->no_update[ $stylesheet ] ) ) {
					$item = $upd->no_update[ $stylesheet ];
				}
			}
			$auto = $type && in_array( $stylesheet, $autos, true );
			if ( $item ) {
				$auto = (bool) apply_filters( 'auto_update_theme', $auto, (object) $item );
			}
			$list[] = array(
				'slug'        => $stylesheet,
				'name'        => wp_strip_all_tags( $t->get( 'Name' ) ),
				'version'     => $t->get( 'Version' ),
				'active'      => ( $stylesheet === $ss || $stylesheet === $tpl ),
				'role'        => $stylesheet === $ss ? ( $ss === $tpl ? 'actief' : 'child' ) : ( $stylesheet === $tpl ? 'parent' : '' ),
				'update'      => ( $has && ! empty( $item['new_version'] ) ) ? $item['new_version'] : null,
				'requires_php' => ( $has && ! empty( $item['requires_php'] ) ) ? (string) $item['requires_php'] : '',
				'auto_update' => $auto,
				'known'       => null !== $item,
			);
		}
		return $list;
	}

	private static function plugin_version_if_active( $plugins, $slug ) {
		foreach ( $plugins as $p ) {
			if ( $p['slug'] === $slug && $p['active'] ) {
				return $p['version'];
			}
		}
		return null;
	}

	private static function match_list( $plugins, $map ) {
		$found = array();
		foreach ( $plugins as $p ) {
			if ( $p['active'] && isset( $map[ $p['slug'] ] ) ) {
				$found[] = $map[ $p['slug'] ];
			}
		}
		return array_values( array_unique( $found ) );
	}

	private static function builders( $plugins, $themes ) {
		$out = array();
		foreach ( $plugins as $p ) {
			if ( $p['active'] && isset( self::BUILDER_PLUGINS[ $p['slug'] ] ) ) {
				$out[] = self::builder_entry( self::BUILDER_PLUGINS[ $p['slug'] ], $p['version'] );
			}
		}
		$tpl = get_template();
		$key = strtolower( $tpl );
		if ( ! empty( self::BUILDER_THEMES[ $key ] ) ) {
			$t     = wp_get_theme( $tpl );
			$out[] = self::builder_entry( self::BUILDER_THEMES[ $key ], $t->get( 'Version' ) );
		}

		// Oxygen en Breakdance vervangen het thema; eerste builder is de hoofdbuilder.
		$seen = array();
		$uniq = array();
		foreach ( $out as $b ) {
			if ( ! isset( $seen[ $b['name'] ] ) ) {
				$seen[ $b['name'] ] = true;
				$uniq[]             = $b;
			}
		}
		if ( ! $uniq ) {
			$classic = self::plugin_version_if_active( $plugins, 'classic-editor' );
			$uniq[]  = array(
				'name'    => $classic ? 'Klassieke editor' : 'Gutenberg',
				'version' => '',
				'major'   => '',
				'label'   => $classic ? 'Klassieke editor' : 'Gutenberg',
			);
		}
		return $uniq;
	}

	private static function builder_entry( $name, $version ) {
		$major = FTWS_Util::major( $version );
		return array(
			'name'    => $name,
			'version' => $version,
			'major'   => $major,
			'label'   => $name . ( '' !== $major ? ' ' . $major : '' ),
		);
	}

	private static function hosting_guess( $plugins ) {
		if ( defined( 'KINSTAMU_VERSION' ) || defined( 'KINSTA_CACHE_ZONE' ) || getenv( 'KINSTA_CACHE_ZONE' ) ) {
			return 'Kinsta';
		}
		$host  = function_exists( 'gethostname' ) ? strtolower( (string) @gethostname() ) : ''; // phpcs:ignore
		$is_sg = 0 === strpos( ABSPATH, '/home/customer/www/' ) || false !== strpos( $host, 'siteground' ) || false !== strpos( $host, 'sgvps' ) || self::plugin_version_if_active( $plugins, 'sg-cachepress' );
		if ( $is_sg ) {
			if ( false !== strpos( $host, 'sgvps' ) ) {
				return 'SG Cloud';
			}
			if ( false !== strpos( $host, 'siteground' ) ) {
				return 'SG GoGeek';
			}
			return 'SiteGround';
		}
		if ( false !== strpos( $host, 'wned' ) || false !== strpos( $host, 'witxl' ) ) {
			return 'WNed';
		}
		return '';
	}

	/**
	 * URL van de gepubliceerde privacypagina, of leeg.
	 * 1. De pagina die in Instellingen > Privacy is gekozen.
	 * 2. Anders: een gepubliceerde pagina met "privacy" in de titel of het adres
	 *    (privacyverklaring, privacybeleid, privacy-statement, ook Complianz-documenten).
	 */
	private static function privacy_page() {
		$id = (int) get_option( 'wp_page_for_privacy_policy' );
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return get_permalink( $id );
		}
		global $wpdb;
		$like  = '%' . $wpdb->esc_like( 'privacy' ) . '%';
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND ( post_name LIKE %s OR post_title LIKE %s OR post_content LIKE %s ) ORDER BY ( post_name LIKE %s ) DESC, ID ASC LIMIT 1",
				$like,
				$like,
				'%' . $wpdb->esc_like( 'cmplz-document type="privacy-statement' ) . '%',
				$like
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $found ? get_permalink( (int) $found ) : '';
	}

	private static function security() {
		$counts = count_users();
		$admins = array();
		foreach ( get_users( array( 'role' => 'administrator', 'number' => 50, 'fields' => array( 'user_login', 'user_email', 'user_registered' ) ) ) as $u ) {
			$admins[] = array(
				'login'      => $u->user_login,
				'email'      => $u->user_email,
				'registered' => $u->user_registered,
			);
		}
		$remote = array();
		foreach ( self::plugins() as $p ) {
			$k = strtolower( $p['slug'] );
			if ( ! empty( self::REMOTE_PLUGINS[ $k ] ) ) {
				$remote[] = self::REMOTE_PLUGINS[ $k ] . ( $p['active'] ? '' : ' (inactief)' );
			}
		}
		return array(
			'admins'       => $admins,
			'remote'       => array_values( array_unique( $remote ) ),
			'admin_count'  => isset( $counts['avail_roles']['administrator'] ) ? (int) $counts['avail_roles']['administrator'] : 0,
			'admin_user'   => (bool) username_exists( 'admin' ),
			'file_edit'    => ! ( ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ),
			'xmlrpc'       => (bool) apply_filters( 'xmlrpc_enabled', true ),
			'users_can_register' => (bool) get_option( 'users_can_register' ),
		);
	}

	private static function activity() {
		global $wpdb;
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$last  = null;
		if ( $types ) {
			$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$last = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)", $types ) ); // phpcs:ignore
		}
		$login = (int) get_option( self::OPT_LAST_LOGIN );
		return array(
			'last_content' => $last ? (int) strtotime( $last . ' UTC' ) : null,
			'last_login'   => $login ? $login : null, // wordt pas bijgehouden vanaf installatie van deze plugin
		);
	}

	private static function tech() {
		global $wpdb;
		$size = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
				DB_NAME,
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			)
		);

		$crons   = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$oldest  = is_array( $crons ) && $crons ? min( array_keys( $crons ) ) : null;
		$overdue = ( $oldest && $oldest < time() ) ? (int) floor( ( time() - $oldest ) / 60 ) : 0;

		return array(
			'db_size_mb'      => $size ? round( $size / 1048576, 1 ) : null,
			'memory_limit'    => ini_get( 'memory_limit' ),
			'wp_memory_limit' => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
			'max_upload_mb'   => round( wp_max_upload_size() / 1048576 ),
			'cron_disabled'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'cron_overdue_min' => $overdue,
			'memory'          => self::memory_stats(),
		);
	}
}
