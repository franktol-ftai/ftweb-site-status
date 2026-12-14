<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hub: verzamelt de rapporten van alle sites, beoordeelt ze en levert het overzicht.
 */
class FTWS_Hub {

	const OPT_ENABLED = 'ftweb_status_hub_enabled';
	const OPT_SITES   = 'ftweb_status_hub_sites';
	const OPT_KEY     = 'ftweb_status_hub_key';
	const OPT_DATA    = 'ftweb_status_hub_data';
	const OPT_SEEN    = 'ftweb_status_hub_seen';
	const OPT_ADMINS  = 'ftweb_status_hub_admins';
	const CRON        = 'ftweb_status_hub_refresh';
	const CRON_ONCE   = 'ftweb_status_hub_refresh_once';

	// Drempels (december 2026: PHP 8.1 is EOL, 8.2 krijgt eind 2026 de laatste beveiligingsupdate).
	const PHP_RED_BELOW         = '8.2';
	const PHP_ORANGE_BELOW      = '8.3';
	const SSL_RED_DAYS          = 7;
	const SSL_ORANGE_DAYS       = 21;
	const AUTO_STUCK_DAYS       = 3;
	const CORE_PENDING_RED_DAYS = 7;
	const STALE_HOURS           = 20;
	const DORMANT_DAYS          = 365;
	const CRON_LATE_MIN         = 360;
	const NEW_ADMIN_DAYS        = 7;

	const HOSTING_OPTIONS = array( 'SG Cloud', 'SG GoGeek', 'WNed', 'Kinsta', 'Extern' );

	/** Servernaam -> hosting, geleerd van sites waarbij de hosting handmatig is ingevuld (1.6.6). */
	private static $learned_hosting = array();

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'refresh' ) );
		add_action( self::CRON_ONCE, array( __CLASS__, 'refresh' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function enabled() {
		return (bool) get_option( self::OPT_ENABLED );
	}

	public static function sites_config() {
		$s = get_option( self::OPT_SITES, array() );
		return is_array( $s ) ? $s : array();
	}

	/* ------------------------------------------------------------------ */
	/* REST: overzicht voor Claude                                         */
	/* ------------------------------------------------------------------ */

	public static function routes() {
		register_rest_route(
			FTWS_NS,
			'/hub',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_hub' ),
				'permission_callback' => array( __CLASS__, 'check_key' ),
			)
		);
	}

	public static function check_key( WP_REST_Request $request ) {
		if ( ! self::enabled() ) {
			return false;
		}
		$given = (string) $request->get_header( 'x-ftweb-key' );
		if ( '' === $given ) {
			$given = (string) $request->get_param( 'key' );
		}
		$expected = (string) get_option( self::OPT_KEY );
		return '' !== $given && '' !== $expected && hash_equals( $expected, $given );
	}

	public static function rest_hub( WP_REST_Request $request ) {
		$data = get_option( self::OPT_DATA );
		if ( empty( $data['sites'] ) ) {
			self::refresh();
			$data = get_option( self::OPT_DATA );
		} elseif ( self::is_stale( $data ) ) {
			self::schedule_background();
		}
		$domains = FTWS_Domains::data();
		if ( $domains && self::is_stale( $domains ) ) {
			FTWS_Domains::schedule_background();
		}

		if ( 'json' === $request->get_param( 'format' ) ) {
			$response = new WP_REST_Response(
				array(
					'sites'   => $data,
					'domains' => $domains,
				),
				200
			);
			$response->header( 'Cache-Control', 'no-store, max-age=0' );
			$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
			return $response;
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo self::render_text( $data ) . "\n" . FTWS_Uptime::render_text() . "\n" . FTWS_Domains::render_text( $domains ); // phpcs:ignore WordPress.Security.EscapeOutput -- platte tekst.
		exit;
	}

	/** Haalt een site uit de opgeslagen resultaten (na verwijderen). */
	public static function forget( $url ) {
		$id   = FTWS_Util::site_id( FTWS_Static::base_url( $url ) );
		$data = get_option( self::OPT_DATA );
		if ( ! empty( $data['sites'] ) ) {
			foreach ( $data['sites'] as $u => $r ) {
				if ( FTWS_Util::site_id( $u ) === $id ) {
					unset( $data['sites'][ $u ] );
				}
			}
			update_option( self::OPT_DATA, $data, false );
		}
	}

	public static function is_stale( $data ) {
		return empty( $data['generated_at'] ) || ( time() - (int) $data['generated_at'] ) > self::STALE_HOURS * HOUR_IN_SECONDS;
	}

	public static function schedule_background() {
		if ( ! wp_next_scheduled( self::CRON_ONCE ) ) {
			wp_schedule_single_event( time(), self::CRON_ONCE );
			spawn_cron();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Verversen                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Haalt alle sites op, of alleen de site met deze URL ($only); de rest blijft dan zoals hij was.
	 */
	public static function refresh( $only = null ) {
		if ( ! self::enabled() ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore
		}

		$home     = home_url();
		$home_key = FTWS_Util::site_id( $home );
		$results  = array();
		$only_id  = $only ? FTWS_Util::site_id( FTWS_Static::base_url( $only ) ) : null;

		if ( $only_id ) {
			$prev = get_option( self::OPT_DATA );
			foreach ( ! empty( $prev['sites'] ) ? $prev['sites'] : array() as $u => $r ) {
				if ( FTWS_Util::site_id( $u ) !== $only_id ) {
					$results[ $u ] = $r;
				}
			}
		}

		// De hub zelf.
		if ( ! $only_id || $only_id === $home_key ) {
			$results[ $home ] = array(
				'url'    => $home,
				'cfg'    => array(
					'hosting'     => '',
					'klant'       => 'FT Webdiensten (hub)',
					'klantnummer' => '',
					'contract'    => '',
					'cookies'     => '',
					'privacy'     => '',
				),
				'type'   => 'wordpress',
				'ok'     => true,
				'self'   => true,
				'ssl'    => FTWS_Util::ssl_info( wp_parse_url( $home, PHP_URL_HOST ) ),
				'report' => FTWS_Agent::build_report(),
			);
		}

		$todo = array();
		foreach ( self::sites_config() as $site ) {
			$sid = FTWS_Util::site_id( FTWS_Static::base_url( $site['url'] ) );
			if ( $sid !== $home_key && ( ! $only_id || $sid === $only_id ) ) {
				$todo[] = $site;
			}
		}

		foreach ( array_chunk( $todo, 10 ) as $batch ) {
			$reqs = array();
			foreach ( $batch as $i => $site ) {
				$reqs[ $i ] = array(
					'url'     => FTWS_Static::is_static_url( $site['url'] )
						? add_query_arg( 'nc', time(), $site['url'] )
						: add_query_arg(
							array(
								'rest_route' => '/' . FTWS_NS . '/report',
								'nc'         => time(),
							),
							trailingslashit( $site['url'] )
						),
					'headers' => array(
						'X-FTWeb-Key'   => $site['key'],
						'Cache-Control' => 'no-cache',
					),
				);
			}
			$responses = FTWS_Util::multi_get( $reqs, 30, false );
			foreach ( $batch as $i => $site ) {
				$parsed                    = self::parse( $site, $responses[ $i ] );
				$results[ $parsed['url'] ] = $parsed;
			}
		}

		self::check_xmlrpc( $results );
		self::scan_cookies( $results, $only );

		$seen_old = get_option( self::OPT_SEEN, array() );
		$seen_old = is_array( $seen_old ) ? $seen_old : array();
		$seen_new = array();
		self::$learned_hosting = self::learn_hosting( $results );
		foreach ( $results as $url => $r ) {
			$results[ $url ] = self::evaluate( $url, $r, $seen_old, $seen_new );
			self::cookie_flags( $results[ $url ] );
		}
		self::compare_own_plugins( $results );
		self::check_new_admins( $results );
		foreach ( $results as $url => $r ) {
			$results[ $url ]['flags'] = self::sort_flags( $r['flags'] );
		}

		update_option( self::OPT_SEEN, $seen_new, false );
		$old_data = get_option( self::OPT_DATA );
		FTWS_History::record( is_array( $old_data ) && ! empty( $old_data['sites'] ) ? $old_data['sites'] : array(), $results );
		update_option(
			self::OPT_DATA,
			array(
				'generated_at' => time(),
				'sites'        => $results,
			),
			false
		);
	}

	public static function cfg( $site ) {
		return array(
			'cookies'     => isset( $site['cookies'] ) ? $site['cookies'] : '',
			'privacy'     => isset( $site['privacy'] ) ? $site['privacy'] : '',
			'hosting'     => isset( $site['hosting'] ) ? $site['hosting'] : '',
			'klant'       => isset( $site['klant'] ) ? $site['klant'] : '',
			'klantnummer' => isset( $site['klantnummer'] ) ? $site['klantnummer'] : '',
			'contract'    => isset( $site['contract'] ) ? $site['contract'] : '',
			'advies'      => isset( $site['advies'] ) ? $site['advies'] : '',
		);
	}

	private static function parse( $site, $res ) {
		if ( FTWS_Static::is_static_url( $site['url'] ) ) {
			return FTWS_Static::parse( $site, $res, self::cfg( $site ) );
		}
		$out = array(
			'url'  => $site['url'],
			'cfg'  => self::cfg( $site ),
			'type' => 'wordpress',
			'ok'   => false,
			'ssl' => FTWS_Util::ssl_info( wp_parse_url( $site['url'], PHP_URL_HOST ) ),
		);

		if ( $res['error'] ) {
			$out['error'] = $res['error'];
			return $out;
		}
		$code = $res['code'];
		$body = json_decode( $res['body'], true );

		if ( 200 !== $code || ! is_array( $body ) || empty( $body['wp_version'] ) ) {
			$msg = 'HTTP ' . $code;
			if ( 401 === $code || 403 === $code ) {
				$msg .= ' (sleutel klopt niet, of een beveiligingsplugin/firewall blokkeert de REST API, bijv. Shield Security: sta namespace ftweb-status toe)';
			} elseif ( 404 === $code ) {
				$msg .= ' (plugin niet actief of REST API uitgeschakeld)';
			} elseif ( 200 === $code ) {
				$msg .= ' maar geen geldig rapport (cache of beveiligingsplugin?)';
			} elseif ( is_array( $body ) && ! empty( $body['message'] ) ) {
				$msg .= ': ' . wp_strip_all_tags( $body['message'] );
			}
			$out['error'] = $msg;
			return $out;
		}

		$out['ok']     = true;
		$out['report'] = $body;
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Beoordelen                                                          */
	/* ------------------------------------------------------------------ */

	/** Cookies en diensten van derden per bereikbare site (niet de hub zelf). Bij één site alleen die. */
	private static function scan_cookies( &$results, $only ) {
		$bases = array();
		foreach ( $results as $url => $r ) {
			if ( ! empty( $r['self'] ) || empty( $r['ok'] ) ) {
				continue;
			}
			if ( null !== $only && FTWS_Util::site_id( $url ) !== FTWS_Util::site_id( $only ) ) {
				continue;
			}
			$bases[ $url ] = FTWS_Static::base_url( $url );
		}
		if ( ! $bases ) {
			return;
		}
		foreach ( FTWS_Cookies::scan( $bases ) as $url => $scan ) {
			$results[ $url ]['cookies'] = $scan;
		}
	}

	/** Signalen over cookies zonder toestemming. Een cookiemelding (gevonden of door jou ingevuld) gaat voor. */
	private static function cookie_flags( &$r ) {
		if ( empty( $r['cookies'] ) || ! empty( $r['self'] ) ) {
			return;
		}
		$scan   = $r['cookies'];
		$rep    = isset( $r['report'] ) ? $r['report'] : array();
		$manual = isset( $r['cfg']['cookies'] ) ? $r['cfg']['cookies'] : '';
		$banner = ! empty( $scan['banners'] ) || ! empty( $rep['privacy']['cookie'] ) || in_array( $manual, array( 'ja', 'cookiewall' ), true );
		$flags  = array_values(
			array_filter(
				isset( $r['flags'] ) ? $r['flags'] : array(),
				function ( $f ) {
					return ! ( 'privacy' === $f['cat'] && preg_match( '/^Tracking/i', $f['text'] ) );
				}
			)
		);
		$need   = FTWS_Cookies::needs_consent( $scan, 'ja' );
		$maybe  = FTWS_Cookies::needs_consent( $scan, 'mogelijk' );
		if ( ! $banner && $need ) {
			$flags[] = array(
				'level' => 'orange',
				'text'  => 'Cookies zonder toestemming: ' . implode( ', ', $need ) . ' (geen cookiemelding gevonden)',
				'cat'   => 'privacy',
			);
		} elseif ( ! $banner && $maybe ) {
			$flags[] = array(
				'level' => 'info',
				'text'  => 'Mogelijk toestemming nodig: ' . implode( ', ', $maybe ) . ' (geen cookiemelding gevonden)',
				'cat'   => 'privacy',
			);
		}
		if ( in_array( 'gfonts', isset( $scan['services'] ) ? $scan['services'] : array(), true ) ) {
			$flags[] = array(
				'level' => 'info',
				'text'  => 'Google Fonts worden van Google-servers geladen (IP-adres van bezoekers gaat naar Google)',
				'cat'   => 'privacy',
			);
		}
		$r['flags'] = $flags;
		$r['level'] = self::level_of( $flags );
	}

	/** Servernaam (gethostname) uit het rapport van een WordPress- of statische site, in kleine letters. */
	private static function server_hostname( $r ) {
		if ( empty( $r['ok'] ) || empty( $r['report'] ) || ! is_array( $r['report'] ) ) {
			return '';
		}
		$rep = $r['report'];
		if ( ! empty( $rep['server']['hostname'] ) && is_string( $rep['server']['hostname'] ) ) {
			return strtolower( trim( $rep['server']['hostname'] ) );
		}
		if ( ! empty( $rep['hostname'] ) && is_string( $rep['hostname'] ) ) {
			return strtolower( trim( $rep['hostname'] ) );
		}
		return '';
	}

	/**
	 * Leert per server welke hosting erbij hoort, van de sites waarbij Frank de hosting zelf heeft ingevuld.
	 * Sites zonder ingevulde hosting op dezelfde server krijgen die hosting (gaat voor de automatische gok).
	 * Staan op één server sites met verschillende ingevulde hosting, dan wordt die server overgeslagen.
	 */
	private static function learn_hosting( $results ) {
		$manual = array();
		foreach ( self::sites_config() as $s ) {
			if ( ! empty( $s['hosting'] ) ) {
				$manual[ FTWS_Util::site_id( FTWS_Static::base_url( $s['url'] ) ) ] = $s['hosting'];
			}
		}
		$map      = array();
		$conflict = array();
		foreach ( $results as $u => $r ) {
			$sid = FTWS_Util::site_id( FTWS_Static::base_url( $u ) );
			$hn  = self::server_hostname( $r );
			if ( '' === $hn || empty( $manual[ $sid ] ) ) {
				continue;
			}
			if ( isset( $map[ $hn ] ) && $map[ $hn ] !== $manual[ $sid ] ) {
				$conflict[ $hn ] = true;
			}
			$map[ $hn ] = $manual[ $sid ];
		}
		foreach ( array_keys( $conflict ) as $hn ) {
			unset( $map[ $hn ] );
		}
		return $map;
	}

	private static function evaluate( $url, $r, $seen_old, &$seen_new ) {
		$flags = array();
		$auto  = 0;
		$now   = time();
		$add   = function ( $level, $text, $cat ) use ( &$flags ) {
			$flags[] = array(
				'level' => $level,
				'text'  => $text,
				'cat'   => $cat,
			);
		};
		$age   = function ( $key ) use ( $url, $seen_old, &$seen_new, $now ) {
			$first                    = isset( $seen_old[ $url ][ $key ] ) ? (int) $seen_old[ $url ][ $key ] : $now;
			$seen_new[ $url ][ $key ] = $first;
			return (int) floor( ( $now - $first ) / DAY_IN_SECONDS );
		};

		// SSL.
		$ssl = $r['ssl'];
		if ( ! empty( $ssl['error'] ) ) {
			$add( 'red', 'SSL-controle mislukt: ' . $ssl['error'], 'ssl' );
		} else {
			if ( empty( $ssl['name_match'] ) ) {
				$add( 'red', 'SSL-certificaat hoort niet bij dit domein', 'ssl' );
			}
			if ( $ssl['days_left'] < self::SSL_RED_DAYS ) {
				$add( 'red', 'SSL-certificaat verloopt over ' . $ssl['days_left'] . ' dagen', 'ssl' );
			} elseif ( $ssl['days_left'] < self::SSL_ORANGE_DAYS ) {
				$add( 'orange', 'SSL-certificaat verloopt over ' . $ssl['days_left'] . ' dagen', 'ssl' );
			}
		}

		$r['hosting'] = $r['cfg']['hosting'] ? $r['cfg']['hosting'] : '';
		if ( ! $r['hosting'] ) {
			// Zelfde server als een site waarbij de hosting is ingevuld: neem die over.
			$hn = self::server_hostname( $r );
			if ( '' !== $hn && isset( self::$learned_hosting[ $hn ] ) ) {
				$r['hosting'] = self::$learned_hosting[ $hn ];
			}
		}

		if ( empty( $r['ok'] ) ) {
			$add( 'red', 'Rapport niet opgehaald: ' . ( isset( $r['error'] ) ? $r['error'] : 'onbekende fout' ), 'bereik' );
		} elseif ( isset( $r['type'] ) && 'static' === $r['type'] ) {
			$rep = $r['report'];
			self::php_flags( $rep['php_version'], $add );
			FTWS_Static::flags( $rep, $add );
			if ( ! empty( $rep['privacy'] ) ) {
				$manual_cookies = isset( $r['cfg']['cookies'] ) ? $r['cfg']['cookies'] : '';
				if ( $rep['privacy']['tracking'] && ! $rep['privacy']['cookie'] && ! in_array( $manual_cookies, array( 'ja', 'cookiewall' ), true ) ) {
					$add( 'info', 'Tracking (' . implode( ', ', $rep['privacy']['tracking'] ) . ') op de homepage zonder herkende cookiebanner', 'privacy' );
				}
				if ( ! $rep['privacy']['page'] && 'ja' !== ( isset( $r['cfg']['privacy'] ) ? $r['cfg']['privacy'] : '' ) ) {
					$add( 'info', 'Geen link naar een privacypagina op de homepage', 'privacy' );
				}
			}
		} else {
			$rep = $r['report'];
			if ( ! $r['hosting'] && ! empty( $rep['hosting_guess'] ) ) {
				$r['hosting'] = $rep['hosting_guess'];
			}

			if ( version_compare( FTWS_VERSION, (string) $rep['plugin_version'], '>' ) ) {
				$add( 'info', 'FTWeb Site Status ' . $rep['plugin_version'] . ' is verouderd (hub: ' . FTWS_VERSION . ')', 'eigen' );
			}

			self::php_flags( $rep['php_version'], $add );

			// WordPress zelf.
			if ( ! empty( $rep['core_update'] ) ) {
				$days = $age( 'core:' . $rep['core_update'] );
				$add( $days >= self::CORE_PENDING_RED_DAYS ? 'red' : 'orange', 'WordPress ' . $rep['wp_version'] . ' -> ' . $rep['core_update'] . ( $days > 0 ? ' (staat al ' . $days . ' dagen open)' : '' ), 'updates' );
			}

			// Plugins en thema's.
			$nolicense = array();
			foreach ( array( 'plugin' => 'plugins', 'theme' => 'themes' ) as $type => $key ) {
				foreach ( (array) $rep[ $key ] as $it ) {
					$check_license = 'theme' === $type ? ( $it['active'] && 'child' !== $it['role'] ) : ( $it['active'] && empty( $it['own'] ) && empty( $it['mu'] ) );
					if ( ! $it['known'] && $check_license ) {
						$nolicense[] = $it['name'];
					}
					if ( empty( $it['update'] ) ) {
						continue;
					}
					$days  = $age( $type . ':' . $it['slug'] . ':' . $it['update'] );
					$big   = FTWS_Util::major( $it['version'] ) !== FTWS_Util::major( $it['update'] );
					$label = ( 'theme' === $type ? 'Thema ' : '' ) . $it['name'] . ' ' . $it['version'] . ' -> ' . $it['update'] . ( $it['active'] ? '' : ' (inactief)' );

					if ( $it['auto_update'] && $days >= self::AUTO_STUCK_DAYS ) {
						$add( 'red', 'Automatische update lijkt vast te lopen: ' . $label . ', al ' . $days . ' dagen', 'updates' );
					} elseif ( ! $it['auto_update'] ) {
						$add( 'orange', 'Handmatige update nodig: ' . $label . ( $big ? ' [grote versiesprong]' : '' ), 'updates' );
					} elseif ( $big ) {
						$add( 'orange', 'Grote versiesprong komt automatisch, site daarna even nakijken: ' . $label, 'updates' );
					} else {
						$auto++;
					}
				}
			}
			if ( $nolicense ) {
				$add( 'info', 'Geen update-informatie (licentie verlopen of handmatige plugin?): ' . implode( ', ', array_unique( $nolicense ) ), 'licentie' );
			}

			// Zichtbaarheid en debug.
			if ( 0 === (int) $rep['blog_public'] && empty( $r['self'] ) ) { // de hub zelf hoort verborgen te zijn
				$add( 'production' === $rep['environment'] ? 'orange' : 'info', 'Zoekmachines worden geblokkeerd (Instellingen > Lezen)', 'seo' );
			}
			if ( ! empty( $rep['debug_display'] ) ) {
				$add( 'orange', 'WP_DEBUG staat aan en toont fouten aan bezoekers', 'techniek' );
			}

			// Beveiliging.
			$sec = $rep['security'];
			if ( ! empty( $sec['admin_user'] ) ) {
				$add( 'orange', 'Er bestaat een gebruiker met de naam "admin"', 'beveiliging' );
			}
			if ( ! empty( $sec['remote'] ) ) {
				$add( 'orange', 'Externe beheertoegang gevonden: ' . implode( ', ', $sec['remote'] ) . '. Gebruik je dit zelf niet? Verwijderen (ook uit mu-plugins).', 'beveiliging' );
			}
			if ( ! empty( $sec['users_can_register'] ) ) {
				$add( 'orange', 'Iedereen kan zich registreren (Instellingen > Algemeen)', 'beveiliging' );
			}
			if ( $sec['admin_count'] > 3 ) {
				$add( 'info', $sec['admin_count'] . ' beheerders, nog allemaal nodig?', 'beveiliging' );
			}
			if ( ! empty( $sec['file_edit'] ) ) {
				$add( 'info', 'Bestandseditor in WordPress staat aan (DISALLOW_FILE_EDIT)', 'beveiliging' );
			}
			// Echte test vanaf de hub gaat voor; anders wat WordPress zelf zegt.
			// Open = WordPress heeft het niet uitgezet EN xmlrpc.php is van buitenaf bereikbaar (niet geblokkeerd door server/firewall).
			$reachable   = isset( $r['xmlrpc_open'] ) && null !== $r['xmlrpc_open'] ? $r['xmlrpc_open'] : true;
			$xmlrpc_open = ! empty( $sec['xmlrpc'] ) && $reachable;
			if ( $xmlrpc_open ) {
				$add( 'info', 'XML-RPC is van buitenaf bereikbaar (xmlrpc.php). Niet nodig? Uitzetten, bijv. in Security Optimizer.', 'beveiliging' );
			}

			// Privacy en cookies (hints; jouw eigen invoer gaat voor).
			if ( ! empty( $rep['privacy'] ) ) {
				$manual_cookies = isset( $r['cfg']['cookies'] ) ? $r['cfg']['cookies'] : '';
				if ( $rep['privacy']['tracking'] && ! $rep['privacy']['cookie'] && ! in_array( $manual_cookies, array( 'ja', 'cookiewall' ), true ) ) {
					$add( 'info', 'Trackingplugin (' . implode( ', ', $rep['privacy']['tracking'] ) . ') zonder cookiebanner-plugin gevonden', 'privacy' );
				}
				if ( ! $rep['privacy']['page'] && 'ja' !== ( isset( $r['cfg']['privacy'] ) ? $r['cfg']['privacy'] : '' ) ) {
					$add( 'info', 'Geen privacypagina ingesteld in WordPress (Instellingen > Privacy)', 'privacy' );
				}
			}

			// Mail.
			if ( $rep['mail']['forms'] && ! $rep['mail']['smtp'] ) {
				$add( 'info', 'Formulieren (' . implode( ', ', $rep['mail']['forms'] ) . ') zonder SMTP-plugin, mail gaat via PHP mail()', 'mail' );
			}

			// Activiteit.
			$last = $rep['activity']['last_content'];
			if ( $last && ( $now - $last ) > self::DORMANT_DAYS * DAY_IN_SECONDS ) {
				$add( 'info', 'Slapende site: inhoud al ' . (int) floor( ( $now - $last ) / DAY_IN_SECONDS ) . ' dagen niet gewijzigd', 'activiteit' );
			}

			// Techniek.
			$tech = $rep['tech'];
			if ( ! empty( $tech['memory'] ) ) {
				$mem = $tech['memory'];
				if ( ! empty( $mem['oom'] ) && $mem['oom'] > time() - 7 * DAY_IN_SECONDS ) {
					$add( 'red', 'PHP-geheugen was op (' . wp_date( 'j M H:i', $mem['oom'] ) . ( $mem['oom_url'] ? ', ' . $mem['oom_url'] : '' ) . '): zet memory_limit hoger', 'techniek' );
				} elseif ( null !== $mem['pct'] && $mem['pct'] >= 80 ) {
					$add( 'orange', 'PHP-geheugen bijna vol: piek ' . $mem['peak_mb'] . ' MB van ' . $mem['limit_mb'] . ' MB (' . $mem['pct'] . '%)', 'techniek' );
				}
			}
			if ( $tech['cron_overdue_min'] > self::CRON_LATE_MIN ) {
				$add( 'orange', 'WP-cron loopt ' . round( $tech['cron_overdue_min'] / 60 ) . ' uur achter' . ( $tech['cron_disabled'] ? ' (WP-cron uit, servercron werkt niet?)' : '' ), 'techniek' );
			}

			$inactive = array();
			foreach ( (array) $rep['plugins'] as $it ) {
				if ( ! $it['active'] ) {
					$inactive[] = $it['name'];
				}
			}
			if ( $inactive ) {
				$add( 'info', count( $inactive ) . ' inactieve plugin(s), overweeg te verwijderen: ' . implode( ', ', $inactive ), 'plugins' );
			}
		}

		$r['flags']        = $flags;
		$r['auto_pending'] = $auto;
		$r['level']        = self::level_of( $flags );
		if ( ! $r['hosting'] ) {
			$r['hosting'] = 'Onbekend';
		}
		return $r;
	}

	private static function php_flags( $version, $add ) {
		if ( version_compare( $version, self::PHP_RED_BELOW, '<' ) ) {
			$add( 'red', 'PHP ' . $version . ' krijgt geen beveiligingsupdates meer', 'php' );
		} elseif ( version_compare( $version, self::PHP_ORANGE_BELOW, '<' ) ) {
			$add( 'orange', 'PHP ' . $version . ' is (bijna) einde ondersteuning, plan een upgrade', 'php' );
		}
	}

	/**
	 * Nieuwe beheerders: vergelijkt met eerder geziene beheerders per site.
	 * De eerste keer geldt als uitgangspunt. Een nieuwe beheerder blijft 7 dagen rood
	 * en geeft direct een melding.
	 */
	private static function check_new_admins( &$results ) {
		$known = get_option( self::OPT_ADMINS, array() );
		$known = is_array( $known ) ? $known : array();
		$now   = time();
		foreach ( $results as $url => $r ) {
			if ( empty( $r['ok'] ) || empty( $r['report']['security']['admins'] ) ) {
				continue;
			}
			$id    = FTWS_Util::site_id( $url );
			$first = ! isset( $known[ $id ] );
			foreach ( $r['report']['security']['admins'] as $a ) {
				$login = $a['login'];
				if ( ! isset( $known[ $id ][ $login ] ) ) {
					$known[ $id ][ $login ] = $first ? 0 : $now; // 0 = bestond al bij eerste controle
					if ( ! $first ) {
						FTWS_Alerts::send(
							'Nieuwe beheerder op ' . FTWS_Util::bare_host( $url ),
							'Er is een nieuwe beheerder "' . $login . '" (' . $a['email'] . ') gevonden op ' . $url . '. Niet zelf aangemaakt? Controleer de site direct.',
							'high'
						);
					}
				}
				$seen = (int) $known[ $id ][ $login ];
				if ( $seen && ( $now - $seen ) < self::NEW_ADMIN_DAYS * DAY_IN_SECONDS ) {
					$results[ $url ]['flags'][] = array(
						'level' => 'red',
						'text'  => 'Nieuwe beheerder: ' . $login . ' (' . $a['email'] . '), gezien op ' . wp_date( 'j M Y', $seen ) . '. Zelf aangemaakt?',
						'cat'   => 'beveiliging',
					);
				}
			}
			$results[ $url ]['level'] = self::level_of( $results[ $url ]['flags'] );
		}
		update_option( self::OPT_ADMINS, $known, false );
	}

	/** Signalen ordenen: rood, oranje, info (volgorde binnen een niveau blijft gelijk). */
	/**
	 * Test per WordPress-site of xmlrpc.php echt bereikbaar is. Open = HTTP 405 met de standaardtekst
	 * van WordPress ("accepts POST requests only"). Al het andere (403, 404, firewall) = dicht.
	 * Alleen voor sites die nog geen uitslag hebben (bij een enkele-site-controle blijft de rest staan).
	 */
	private static function check_xmlrpc( &$results ) {
		$reqs = array();
		foreach ( $results as $url => $r ) {
			if ( ! empty( $r['ok'] ) && ( ! isset( $r['type'] ) || 'wordpress' === $r['type'] ) && ! array_key_exists( 'xmlrpc_open', $r ) ) {
				$reqs[ $url ] = array( 'url' => trailingslashit( $url ) . 'xmlrpc.php' );
			}
		}
		foreach ( array_chunk( $reqs, 10, true ) as $batch ) {
			foreach ( FTWS_Util::multi_get( $batch, 15, false ) as $url => $res ) {
				if ( $res['error'] ) {
					$results[ $url ]['xmlrpc_open'] = null; // onbekend, val terug op WordPress zelf
				} else {
					$results[ $url ]['xmlrpc_open'] = 405 === $res['code'] && false !== stripos( $res['body'], 'POST requests only' );
				}
			}
		}
	}

	public static function sort_flags( $flags ) {
		$order = array(
			'red'    => 0,
			'orange' => 1,
			'info'   => 2,
		);
		$i     = 0;
		foreach ( $flags as $k => $f ) {
			$flags[ $k ]['_o'] = $order[ $f['level'] ] * 1000 + $i++;
		}
		usort(
			$flags,
			function ( $a, $b ) {
				return $a['_o'] - $b['_o'];
			}
		);
		foreach ( $flags as $k => $f ) {
			unset( $flags[ $k ]['_o'] );
		}
		return $flags;
	}

	public static function level_of( $flags ) {
		$level = 'green';
		foreach ( $flags as $f ) {
			if ( 'red' === $f['level'] ) {
				return 'red';
			}
			if ( 'orange' === $f['level'] ) {
				$level = 'orange';
			}
		}
		return $level;
	}

	/** Vergelijkt je eigen FTWeb-plugins over alle sites en meldt waar een oudere versie draait. */
	private static function compare_own_plugins( &$results ) {
		$newest = array();
		foreach ( $results as $r ) {
			if ( empty( $r['ok'] ) ) {
				continue;
			}
			foreach ( isset( $r['report']['plugins'] ) ? (array) $r['report']['plugins'] : array() as $p ) {
				if ( ! empty( $p['own'] ) && ( ! isset( $newest[ $p['slug'] ] ) || version_compare( $p['version'], $newest[ $p['slug'] ]['version'], '>' ) ) ) {
					$newest[ $p['slug'] ] = array(
						'version' => $p['version'],
						'name'    => $p['name'],
					);
				}
			}
		}
		foreach ( $results as $url => $r ) {
			if ( empty( $r['ok'] ) ) {
				continue;
			}
			foreach ( isset( $r['report']['plugins'] ) ? (array) $r['report']['plugins'] : array() as $p ) {
				// FTWeb Site Status zelf wordt al apart gemeld ("is verouderd (hub: …)").
				if ( ! empty( $p['own'] ) && 'ftweb-site-status' !== $p['slug'] && version_compare( $p['version'], $newest[ $p['slug'] ]['version'], '<' ) ) {
					$results[ $url ]['flags'][] = array(
						'level' => 'orange',
						'text'  => 'Eigen plugin verouderd: ' . $p['name'] . ' ' . $p['version'] . ' (nieuwste in gebruik: ' . $newest[ $p['slug'] ]['version'] . ')',
						'cat'   => 'eigen',
					);
				}
			}
			$results[ $url ]['level'] = self::level_of( $results[ $url ]['flags'] );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Weergave                                                            */
	/* ------------------------------------------------------------------ */

	public static function sorted( $data ) {
		$sites = isset( $data['sites'] ) && is_array( $data['sites'] ) ? $data['sites'] : array();
		$order = array(
			'red'    => 0,
			'orange' => 1,
			'green'  => 2,
		);
		uasort(
			$sites,
			function ( $a, $b ) use ( $order ) {
				$d = $order[ $a['level'] ] - $order[ $b['level'] ];
				return 0 !== $d ? $d : strcmp( FTWS_Util::bare_host( $a['url'] ), FTWS_Util::bare_host( $b['url'] ) );
			}
		);
		return $sites;
	}

	public static function builder_label( $r ) {
		if ( isset( $r['type'] ) && 'static' === $r['type'] ) {
			return 'Statisch';
		}
		if ( empty( $r['ok'] ) || empty( $r['report']['builders'] ) ) {
			return '-';
		}
		return implode( ' + ', wp_list_pluck( $r['report']['builders'], 'label' ) );
	}

	public static function render_text( $data ) {
		if ( empty( $data['sites'] ) ) {
			return "WEBSITES\nNog geen gegevens.\n";
		}
		$sites  = self::sorted( $data );
		$cnt    = array(
			'red'    => 0,
			'orange' => 0,
			'green'  => 0,
		);
		$labels = self::text_labels();
		foreach ( $sites as $s ) {
			$cnt[ $s['level'] ]++;
		}

		$o   = array();
		$o[] = 'FTWEB ONDERHOUDSOVERZICHT';
		$o[] = 'Websites gecontroleerd: ' . wp_date( 'Y-m-d H:i', $data['generated_at'] ) . ' (' . wp_timezone_string() . ')';
		$o[] = 'Sites: ' . count( $sites ) . ' | Rood: ' . $cnt['red'] . ' | Oranje: ' . $cnt['orange'] . ' | Groen: ' . $cnt['green'];
		$o[] = '';
		$o[] = 'WEBSITES';

		foreach ( $sites as $s ) {
			$meta = array( 'hosting: ' . $s['hosting'] );
			if ( $s['cfg']['klant'] ) {
				$meta[] = 'klant: ' . $s['cfg']['klant'] . ( ! empty( $s['cfg']['klantnummer'] ) ? ' (#' . $s['cfg']['klantnummer'] . ')' : '' );
			}
			if ( $s['cfg']['contract'] ) {
				$meta[] = 'contract: ' . $s['cfg']['contract'];
			}
			$o[] = '[' . $labels[ $s['level'] ] . '] ' . FTWS_Util::bare_host( $s['url'] ) . ' | ' . implode( ' | ', $meta );
			if ( ! empty( $s['ok'] ) && 'static' === $s['type'] ) {
				$o[] = '  Statische site | PHP ' . $s['report']['php_version'] . ' | ' . $s['report']['file_count'] . ' bestanden bewaakt | SSL ' . ( isset( $s['ssl']['days_left'] ) ? $s['ssl']['days_left'] . ' d' : '?' );
			} elseif ( ! empty( $s['ok'] ) ) {
				$rep = $s['report'];
				$o[] = '  WP ' . $rep['wp_version'] . ' | PHP ' . $rep['php_version'] . ' | builder: ' . self::builder_label( $s ) . ( $rep['woocommerce'] ? ' | WooCommerce ' . $rep['woocommerce'] : '' ) . ' | SSL ' . ( isset( $s['ssl']['days_left'] ) ? $s['ssl']['days_left'] . ' d' : '?' );
			}
			foreach ( $s['flags'] as $f ) {
				$o[] = '  - ' . $labels[ $f['level'] ] . ': ' . $f['text'];
			}
			if ( $s['auto_pending'] ) {
				$o[] = '  - ROUTINE: ' . $s['auto_pending'] . ' kleine update(s) wachten op automatische installatie';
			}
			if ( ! empty( $s['ok'] ) ) {
				$pl = array();
				foreach ( $s['report']['plugins'] as $p ) {
					if ( empty( $p['mu'] ) ) {
						$pl[] = $p['slug'] . ' ' . $p['version'] . ( $p['active'] ? '' : ' (inactief)' );
					}
				}
				$o[] = '  Plugins: ' . implode( '; ', $pl );
				$tl  = array();
				foreach ( $s['report']['themes'] as $t ) {
					$tl[] = $t['slug'] . ' ' . $t['version'] . ( $t['role'] ? ' (' . $t['role'] . ')' : '' );
				}
				$o[] = "  Thema's: " . implode( '; ', $tl );
			}
			$o[] = '';
		}
		return implode( "\n", $o ) . "\n";
	}

	public static function text_labels() {
		return array(
			'red'    => 'ROOD',
			'orange' => 'ORANJE',
			'green'  => 'GROEN',
			'info'   => 'INFO',
		);
	}

	/** Compacte data voor het dashboard (JavaScript). */
	public static function dashboard_rows( $data ) {
		$rows    = array();
		$uptime  = FTWS_Uptime::state();
		$clients = FTWS_Ftweb::apply_vok( FTWS_CRM::clients() );
		foreach ( self::sorted( $data ) as $s ) {
			$rep    = ! empty( $s['ok'] ) ? $s['report'] : array();
			$g      = function ( $k, $default = null ) use ( $rep ) {
				return isset( $rep[ $k ] ) ? $rep[ $k ] : $default;
			};
			$type   = isset( $s['type'] ) ? $s['type'] : 'wordpress';
			$id     = FTWS_Util::site_id( $s['url'] );
			$rows[] = array(
				'id'         => $id,
				'url'        => $s['url'],
				'admin_url'  => 'static' === $type ? '' : trailingslashit( $s['url'] ) . 'wp-admin/',
				'type'       => $type,
				'host'       => FTWS_Util::bare_host( $s['url'] ),
				'level'      => $s['level'],
				'klant'      => ( ! empty( $s['cfg']['klantnummer'] ) && ! empty( $clients[ $s['cfg']['klantnummer'] ]['naam'] ) ) ? $clients[ $s['cfg']['klantnummer'] ]['naam'] : $s['cfg']['klant'],
				'klantnr'    => isset( $s['cfg']['klantnummer'] ) ? $s['cfg']['klantnummer'] : '',
				'avg'        => ( ! empty( $s['cfg']['klantnummer'] ) && ! empty( $clients[ $s['cfg']['klantnummer'] ]['avg'] ) ) ? $clients[ $s['cfg']['klantnummer'] ]['avg'] : '',
				'cookies'    => isset( $s['cfg']['cookies'] ) ? $s['cfg']['cookies'] : '',
				'privacy'    => isset( $s['cfg']['privacy'] ) ? $s['cfg']['privacy'] : '',
				'privacy_detect' => $g( 'privacy' ),
				'cookie_scan'    => ! empty( $s['cookies'] ) ? FTWS_Cookies::describe( $s['cookies'] ) : null,
				'contract'   => $s['cfg']['contract'],
				'hosting'    => $s['hosting'],
				'builders'   => 'static' === $type ? array( 'Statisch' ) : wp_list_pluck( (array) $g( 'builders', array() ), 'label' ),
				'builder'    => self::builder_label( $s ),
				'php'        => (string) $g( 'php_version', '' ),
				'php_minor'  => $g( 'php_version' ) ? FTWS_Util::minor( $g( 'php_version' ) ) : '',
				'wp'         => (string) $g( 'wp_version', '' ),
				'woo'        => $g( 'woocommerce' ),
				'ssl_days'   => isset( $s['ssl']['days_left'] ) ? $s['ssl']['days_left'] : null,
				'flags'      => $s['flags'],
				'auto'       => $s['auto_pending'],
				'error'      => isset( $s['error'] ) ? $s['error'] : '',
				'plugins'    => (array) $g( 'plugins', array() ),
				'themes'     => (array) $g( 'themes', array() ),
				'mail'       => $g( 'mail' ),
				'security'   => $g( 'security' ),
				'activity'   => $g( 'activity' ),
				'tech'       => $g( 'tech' ),
				'db'         => (string) $g( 'db_version', '' ),
				'server'     => $g( 'server' ),
				'files'      => 'static' === $type ? array(
					'count'   => $g( 'file_count', 0 ),
					'changes' => $g( 'changes' ),
					'recent'  => $g( 'recent_files', array() ),
				) : null,
				'uptime'     => isset( $uptime['sites'][ $id ] ) ? $uptime['sites'][ $id ] : null,
			);
		}
		return $rows;
	}
}
