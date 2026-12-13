<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Domeinoverzicht: DNS, website, mail (MX/SPF/DMARC), SSL en vervaldatum per domein.
 */
class FTWS_Domains {

	const OPT_LIST  = 'ftweb_status_domains';
	const OPT_DATA  = 'ftweb_status_domain_data';
	const OPT_RDAP  = 'ftweb_status_rdap_cache';
	const CRON      = 'ftweb_status_domains_refresh';
	const CRON_ONCE = 'ftweb_status_domains_refresh_once';

	const RDAP_CACHE_DAYS = 7;

	const MAIL_PROVIDERS = array(
		'google.com'            => 'Google Workspace',
		'googlemail.com'        => 'Google Workspace',
		'outlook.com'           => 'Microsoft 365',
		'mailspamprotection.com' => 'SiteGround',
		'siteground'            => 'SiteGround',
		'wned'                  => 'WNed',
		'witxl'                 => 'WNed',
		'transip'               => 'TransIP',
		'mijndomein'            => 'Mijndomein',
		'one.com'               => 'One.com',
		'strato'                => 'Strato',
		'zxcs'                  => 'ZXCS',
		'antagonist'            => 'Antagonist',
		'hostnet'               => 'Hostnet',
		'versio'                => 'Versio',
		'vimexx'                => 'Vimexx',
		'zoho'                  => 'Zoho',
		'protonmail'            => 'Proton',
		'icloud.com'            => 'iCloud',
		'kpnmail'               => 'KPN',
		'ziggo'                 => 'Ziggo',
	);

	const DNS_PROVIDERS = array(
		'siteground'  => 'SiteGround',
		'cloudflare'  => 'Cloudflare',
		'kinsta'      => 'Kinsta',
		'wned'        => 'WNed',
		'witxl'       => 'WNed',
		'transip'     => 'TransIP',
		'mijndomein'  => 'Mijndomein',
		'openprovider' => 'Openprovider',
		'one.com'     => 'One.com',
		'strato'      => 'Strato',
		'hostnet'     => 'Hostnet',
		'versio'      => 'Versio',
		'vimexx'      => 'Vimexx',
		'antagonist'  => 'Antagonist',
		'domaincontrol' => 'GoDaddy',
	);

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'refresh' ) );
		add_action( self::CRON_ONCE, array( __CLASS__, 'refresh' ) );
	}

	public static function config() {
		$l = get_option( self::OPT_LIST, array() );
		return is_array( $l ) ? $l : array();
	}

	public static function data() {
		$d = get_option( self::OPT_DATA );
		return is_array( $d ) ? $d : null;
	}

	public static function schedule_background() {
		if ( ! wp_next_scheduled( self::CRON_ONCE ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_ONCE );
			spawn_cron();
		}
	}

	/** Alle te controleren domeinen: de lijst plus de domeinen van gekoppelde sites. */
	public static function all_domains() {
		$out = array();
		foreach ( self::config() as $row ) {
			$d         = FTWS_Util::bare_host( $row['domain'] );
			$out[ $d ] = array(
				'domain'      => $d,
				'klant'       => isset( $row['klant'] ) ? $row['klant'] : '',
				'klantnummer' => isset( $row['klantnummer'] ) ? $row['klantnummer'] : '',
				'soort'       => isset( $row['soort'] ) ? $row['soort'] : '',
			);
		}
		foreach ( FTWS_Hub::sites_config() as $s ) {
			$d = FTWS_Util::bare_host( $s['url'] );
			if ( ! isset( $out[ $d ] ) ) {
				$out[ $d ] = array(
					'domain'      => $d,
					'klant'       => isset( $s['klant'] ) ? $s['klant'] : '',
					'klantnummer' => isset( $s['klantnummer'] ) ? $s['klantnummer'] : '',
				);
			} else {
				// Lege klantgegevens in de domeinlijst aanvullen vanuit de website.
				foreach ( array( 'klant', 'klantnummer' ) as $f ) {
					if ( '' === $out[ $d ][ $f ] && ! empty( $s[ $f ] ) ) {
						$out[ $d ][ $f ] = $s[ $f ];
					}
				}
			}
		}
		// Domeinen die bij WNed geregistreerd staan (koppeling met ftweb.nl).
		foreach ( FTWS_Ftweb::wned_map() as $d => $w ) {
			if ( ! isset( $out[ $d ] ) ) {
				$out[ $d ] = array(
					'domain'      => $d,
					'klant'       => '',
					'klantnummer' => '',
				);
			}
		}
		ksort( $out );
		return $out;
	}

	/** IP-adres -> hosting, op basis van de sites waarvan de hosting bekend is. */
	private static function ip_map() {
		$map  = array();
		$data = get_option( FTWS_Hub::OPT_DATA );
		$hosting_by_host = array();
		if ( ! empty( $data['sites'] ) ) {
			foreach ( $data['sites'] as $s ) {
				if ( ! empty( $s['hosting'] ) && 'Onbekend' !== $s['hosting'] ) {
					$hosting_by_host[ FTWS_Util::bare_host( $s['url'] ) ] = $s['hosting'];
				}
			}
		}
		foreach ( FTWS_Hub::sites_config() as $s ) {
			if ( ! empty( $s['hosting'] ) ) {
				$hosting_by_host[ FTWS_Util::bare_host( $s['url'] ) ] = $s['hosting'];
			}
		}
		foreach ( $hosting_by_host as $host => $hosting ) {
			foreach ( array( $host, 'www.' . $host ) as $h ) {
				foreach ( self::records( $h, DNS_A ) as $rec ) {
					if ( ! empty( $rec['ip'] ) ) {
						$map[ $rec['ip'] ] = $hosting;
					}
				}
			}
		}
		return $map;
	}

	private static function records( $name, $type ) {
		$r = @dns_get_record( $name, $type ); // phpcs:ignore
		return is_array( $r ) ? $r : array();
	}

	private static function provider( $hosts, $map ) {
		foreach ( $hosts as $h ) {
			foreach ( $map as $needle => $label ) {
				if ( false !== strpos( $h, $needle ) ) {
					return $label;
				}
			}
		}
		if ( ! $hosts ) {
			return '';
		}
		$parts = explode( '.', $hosts[0] );
		return implode( '.', array_slice( $parts, -2 ) );
	}

	/* ------------------------------------------------------------------ */

	public static function refresh() {
		if ( ! FTWS_Hub::enabled() ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore
		}

		FTWS_Ftweb::fetch();
		$wned    = FTWS_Ftweb::wned_map();
		$domains = self::all_domains();
		$ipmap   = self::ip_map();
		$sites   = array();
		foreach ( FTWS_Hub::sites_config() as $s ) {
			$sites[ FTWS_Util::bare_host( $s['url'] ) ] = true;
		}
		$sites[ FTWS_Util::bare_host( home_url() ) ] = true;

		$items = array();

		// 1. DNS.
		foreach ( $domains as $d => $row ) {
			$a    = array();
			$cname = '';
			foreach ( self::records( $d, DNS_A ) as $rec ) {
				$a[] = $rec['ip'];
			}
			$www = array();
			foreach ( self::records( 'www.' . $d, DNS_A | DNS_CNAME ) as $rec ) {
				if ( 'CNAME' === $rec['type'] ) {
					$cname = $rec['target'];
				} elseif ( ! empty( $rec['ip'] ) ) {
					$www[] = $rec['ip'];
				}
			}
			$mx = self::records( $d, DNS_MX );
			usort(
				$mx,
				function ( $x, $y ) {
					return $x['pri'] - $y['pri'];
				}
			);
			$mx_hosts = array_map( 'strtolower', wp_list_pluck( $mx, 'target' ) );
			$ns_hosts = array_map( 'strtolower', wp_list_pluck( self::records( $d, DNS_NS ), 'target' ) );

			$spf = array();
			foreach ( self::records( $d, DNS_TXT ) as $rec ) {
				$txt = isset( $rec['txt'] ) ? $rec['txt'] : '';
				if ( 0 === stripos( $txt, 'v=spf1' ) ) {
					$spf[] = $txt;
				}
			}
			$dmarc = '';
			foreach ( self::records( '_dmarc.' . $d, DNS_TXT ) as $rec ) {
				if ( isset( $rec['txt'] ) && 0 === stripos( $rec['txt'], 'v=DMARC1' ) ) {
					$dmarc = $rec['txt'];
				}
			}
			$dmarc_policy = '';
			if ( $dmarc && preg_match( '/\bp=(\w+)/i', $dmarc, $m ) ) {
				$dmarc_policy = strtolower( $m[1] );
			}

			$ips     = $a ? $a : $www;
			$hosting = '';
			foreach ( $ips as $ip ) {
				if ( isset( $ipmap[ $ip ] ) ) {
					$hosting = $ipmap[ $ip ];
					break;
				}
			}
			if ( ! $hosting && $ips ) {
				$rdns = strtolower( (string) @gethostbyaddr( $ips[0] ) ); // phpcs:ignore
				if ( false !== strpos( $rdns, 'googleusercontent' ) ) {
					$hosting = 'Google Cloud (SG/Kinsta?)';
				} elseif ( false !== strpos( $rdns, 'wned' ) || false !== strpos( $rdns, 'witxl' ) ) {
					$hosting = 'WNed';
				} elseif ( $rdns && $rdns !== $ips[0] ) {
					$hosting = $rdns;
				} else {
					$hosting = $ips[0];
				}
			}

			$items[ $d ] = array(
				'domain'       => $d,
				'klant'        => $row['klant'],
				'klantnummer'  => $row['klantnummer'],
				'is_site'      => isset( $sites[ $d ] ),
				'a'            => $a,
				'www'          => $cname ? 'CNAME ' . $cname : implode( ', ', $www ),
				'hosting'      => $hosting,
				'ns'           => $ns_hosts,
				'dns'          => self::provider( $ns_hosts, self::DNS_PROVIDERS ),
				'mx'           => $mx_hosts,
				'mail'         => self::provider( $mx_hosts, self::MAIL_PROVIDERS ),
				'spf'          => $spf,
				'dmarc'        => $dmarc_policy,
				'http'         => null,
				'ssl'          => null,
				'expires'      => null,
				'wned'         => isset( $wned[ $d ] ) ? $wned[ $d ] : null,
				'soort'        => isset( $row['soort'] ) ? $row['soort'] : '',
			);
		}

		// 2. Website (parallel), alleen voor domeinen met een IP.
		$reqs = array();
		foreach ( $items as $d => $it ) {
			if ( $it['a'] || $it['www'] ) {
				$reqs[ $d ] = array( 'url' => 'https://' . $d . '/' );
			}
		}
		foreach ( array_chunk( $reqs, 12, true ) as $batch ) {
			foreach ( FTWS_Util::multi_get( $batch, 20, true ) as $d => $res ) {
				$items[ $d ]['http'] = self::http_result( $res );
			}
		}
		// Werkt https niet (bijv. certificaat van een ander domein), dan ook http proberen: veel doorverwijzingen staan alleen daar.
		$retry = array();
		foreach ( $items as $d => $it ) {
			if ( ! empty( $it['http']['error'] ) ) {
				$retry[ $d ] = array( 'url' => 'http://' . $d . '/' );
			}
		}
		foreach ( array_chunk( $retry, 12, true ) as $batch ) {
			foreach ( FTWS_Util::multi_get( $batch, 20, true ) as $d => $res ) {
				if ( ! $res['error'] && $res['code'] < 400 ) {
					$h                   = self::http_result( $res );
					$h['via_http']       = true;
					$h['https_error']    = $items[ $d ]['http']['error'];
					$items[ $d ]['http'] = $h;
				}
			}
		}

		// 3. SSL en vervaldatum.
		$rdap = get_option( self::OPT_RDAP, array() );
		$rdap = is_array( $rdap ) ? $rdap : array();
		foreach ( $items as $d => $it ) {
			if ( $it['a'] ) {
				$items[ $d ]['ssl'] = FTWS_Util::ssl_info( $d, 6 );
			}
			if ( ! empty( $it['wned']['verloopt'] ) ) {
				$ts                     = (int) $it['wned']['verloopt'];
				$items[ $d ]['expires'] = array(
					'status' => 'ok',
					'date'   => $ts,
					'days'   => (int) floor( ( $ts - time() ) / DAY_IN_SECONDS ),
					'bron'   => 'WNed',
				);
			} else {
				$items[ $d ]['expires'] = self::expiry( $d, $rdap );
			}
		}
		update_option( self::OPT_RDAP, $rdap, false );

		// 4. Beoordelen.
		foreach ( $items as $d => $it ) {
			$items[ $d ]['cancelled'] = ! empty( $it['wned']['staat'] ) && 'opgezegd' === $it['wned']['staat'];
			$items[ $d ]['flags'] = self::evaluate( $it );
			$items[ $d ]['level'] = FTWS_Hub::level_of( $items[ $d ]['flags'] );
		}

		update_option(
			self::OPT_DATA,
			array(
				'generated_at' => time(),
				'items'        => $items,
			),
			false
		);
	}

	/**
	 * Vervaldatum via RDAP. .nl-domeinen hebben geen openbare vervaldatum (SIDN verlengt automatisch).
	 */
	/**
	 * Registratiegegevens via RDAP (rdap.org verwijst door naar de juiste registry, voor .nl naar SIDN):
	 * vervaldatum (niet openbaar bij .nl), registrar en status. Een week bewaard.
	 */
	private static function expiry( $d, &$cache ) {
		if ( isset( $cache[ $d ] ) && ( time() - $cache[ $d ]['checked'] ) < self::RDAP_CACHE_DAYS * DAY_IN_SECONDS && isset( $cache[ $d ]['result']['v'] ) ) {
			return $cache[ $d ]['result'];
		}
		$res    = wp_remote_get(
			'https://rdap.org/domain/' . rawurlencode( $d ),
			array(
				'timeout'     => 12,
				'redirection' => 5,
				'headers'     => array( 'Accept' => 'application/rdap+json' ),
			)
		);
		$result = self::parse_rdap( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ? json_decode( wp_remote_retrieve_body( $res ), true ) : null, $d );
		$cache[ $d ] = array(
			'checked' => time(),
			'result'  => $result,
		);
		return $result;
	}

	/** RDAP-antwoord lezen. */
	public static function parse_rdap( $json, $d ) {
		$tld    = substr( strrchr( $d, '.' ), 1 );
		$result = array(
			'v'         => 2,
			'status'    => in_array( $tld, array( 'nl', 'be', 'frl', 'amsterdam' ), true ) ? 'n.v.t.' : 'onbekend',
			'registrar' => '',
			'states'    => array(),
		);
		if ( ! is_array( $json ) ) {
			return $result;
		}
		foreach ( isset( $json['events'] ) ? (array) $json['events'] : array() as $ev ) {
			if ( isset( $ev['eventAction'], $ev['eventDate'] ) && 'expiration' === $ev['eventAction'] ) {
				$ts               = strtotime( $ev['eventDate'] );
				$result['status'] = 'ok';
				$result['date']   = $ts;
				$result['days']   = (int) floor( ( $ts - time() ) / DAY_IN_SECONDS );
			}
		}
		$result['states'] = array_values( array_map( 'strval', isset( $json['status'] ) ? (array) $json['status'] : array() ) );
		$find             = function ( $entities ) use ( &$find ) {
			foreach ( (array) $entities as $e ) {
				if ( ! empty( $e['roles'] ) && in_array( 'registrar', (array) $e['roles'], true ) ) {
					if ( ! empty( $e['vcardArray'][1] ) ) {
						foreach ( $e['vcardArray'][1] as $prop ) {
							if ( isset( $prop[0], $prop[3] ) && 'fn' === $prop[0] && is_string( $prop[3] ) ) {
								return $prop[3];
							}
						}
					}
					if ( ! empty( $e['handle'] ) ) {
						return (string) $e['handle'];
					}
				}
				if ( ! empty( $e['entities'] ) ) {
					$x = $find( $e['entities'] );
					if ( $x ) {
						return $x;
					}
				}
			}
			return '';
		};
		$result['registrar'] = sanitize_text_field( $find( isset( $json['entities'] ) ? $json['entities'] : array() ) );
		return $result;
	}

	private static function evaluate( $it ) {
		$f   = array();
		$add = function ( $level, $text, $cat ) use ( &$f ) {
			$f[] = array(
				'level' => $level,
				'text'  => $text,
				'cat'   => $cat,
			);
		};

		// Status bij de registry (RDAP), voor domeinen die niet via WNed lopen.
		$states = isset( $it['expires']['states'] ) ? (array) $it['expires']['states'] : array();
		foreach ( $states as $st ) {
			if ( preg_match( '/inactive|quarantine|redemption|pending ?delete|hold|suspend/i', $st ) && empty( $it['wned'] ) ) {
				$add( 'red', 'Status bij de registry: ' . $st, 'domein' );
				break;
			}
		}

		// Opgezegd bij WNed: geen alarm, alleen ter info.
		if ( ! empty( $it['wned']['staat'] ) && 'opgezegd' === $it['wned']['staat'] ) {
			$add( 'info', 'Opgezegd bij WNed', 'domein' );
			return $f;
		}

		$has_web = $it['a'] || $it['www'];
		$reg = self::is_registration_only( $it );
		if ( $reg ) {
			// Domeinregistratie: geen meldingen over website of DNS-opzet.
		} elseif ( ! $has_web && ! $it['mx'] ) {
			$add( 'info', 'Geen website en geen mail (geparkeerd of ongebruikt?)', 'dns' );
		} elseif ( ! $has_web ) {
			$add( 'info', 'Alleen mail, geen website', 'dns' );
		} elseif ( ! $it['a'] ) {
			$add( 'orange', 'Alleen www werkt, het hoofddomein zelf heeft geen A-record', 'dns' );
		}

		if ( $reg ) {
			$add( 'info', 'Domeinregistratie, geen hosting' . ( 'registratie' === ( isset( $it['soort'] ) ? $it['soort'] : '' ) ? '' : ' (standaardpagina van de server gevonden)' ), 'dns' );
		}
		if ( ! $reg && ! empty( $it['http']['via_http'] ) ) {
			$add( 'orange', ( self::redirect_target( $it ) ? 'Doorverwijzing' : 'Website' ) . ' werkt alleen via http, https geeft: ' . $it['http']['https_error'], 'ssl' );
		}
		if ( $it['http'] && ! $reg && empty( $it['http']['via_http'] ) ) {
			$h = $it['http'];
			if ( $h['error'] ) {
				$add( $it['is_site'] ? 'red' : 'orange', 'Website reageert niet via https: ' . $h['error'], 'web' );
			} elseif ( $h['code'] >= 500 ) {
				$add( 'red', 'Serverfout HTTP ' . $h['code'], 'web' );
			} elseif ( $h['code'] >= 400 ) {
				$add( 'orange', 'Website geeft HTTP ' . $h['code'], 'web' );
			}
		}

		if ( $it['a'] && $it['ssl'] && ! $reg && empty( $it['http']['via_http'] ) ) {
			$s = $it['ssl'];
			if ( ! empty( $s['error'] ) ) {
				$add( 'orange', 'Geen werkend SSL: ' . $s['error'], 'ssl' );
			} else {
				if ( empty( $s['name_match'] ) ) {
					$add( 'orange', 'SSL-certificaat hoort niet bij dit domein', 'ssl' );
				}
				if ( $s['days_left'] < FTWS_Hub::SSL_RED_DAYS ) {
					$add( 'red', 'SSL verloopt over ' . $s['days_left'] . ' dagen', 'ssl' );
				} elseif ( $s['days_left'] < FTWS_Hub::SSL_ORANGE_DAYS ) {
					$add( 'orange', 'SSL verloopt over ' . $s['days_left'] . ' dagen', 'ssl' );
				}
			}
		}

		if ( $it['mx'] ) {
			if ( ! $it['spf'] ) {
				$add( 'orange', 'Mail zonder SPF-record, kans op spam-map', 'mail' );
			} elseif ( count( $it['spf'] ) > 1 ) {
				$add( 'orange', 'Meerdere SPF-records, dat maakt SPF ongeldig', 'mail' );
			} elseif ( preg_match( '/\+all\b/i', $it['spf'][0] ) ) {
				$add( 'red', 'SPF staat op +all: iedereen mag namens dit domein mailen', 'mail' );
			}
			if ( ! $it['dmarc'] ) {
				$add( 'info', 'Geen DMARC-record', 'mail' );
			}
		}

		$w    = isset( $it['wned'] ) ? $it['wned'] : null;
		$auto = ( $w && isset( $w['auto_renew'] ) ) ? $w['auto_renew'] : null;
		if ( isset( $it['expires']['days'] ) ) {
			$days = $it['expires']['days'];
			$txt  = $days < 0 ? 'Domein is ' . abs( $days ) . ' dagen geleden verlopen' : 'Domein verloopt over ' . $days . ' dagen';
			if ( true === $auto ) {
				// Verlengt automatisch bij WNed: alleen ter info, tenzij de datum al voorbij is.
				if ( $days < 0 ) {
					$add( 'orange', $txt . ', terwijl WNed het als actief toont', 'domein' );
				} elseif ( $days < 30 ) {
					$add( 'info', $txt . ' (verlengt automatisch)', 'domein' );
				}
			} elseif ( $days < 7 ) {
				$add( 'red', $txt . ( false === $auto ? ', automatisch verlengen staat uit' : '' ), 'domein' );
			} elseif ( $days < 30 ) {
				$add( 'orange', $txt . ( false === $auto ? ', automatisch verlengen staat uit' : '' ), 'domein' );
			}
		}
		if ( $w && empty( $w['staat'] ) && ! empty( $w['status'] ) && ! is_numeric( $w['status'] ) && preg_match( '/expir|verlop|quarant|cancel|opgezegd|delet|suspend|transfer.?out/i', $w['status'] ) ) {
			$add( 'red', 'Status bij WNed: ' . $w['status'], 'domein' );
		}
		return $f;
	}

	/* ------------------------------------------------------------------ */

	/** Standaardpagina's van hosters en parkeerpagina's: er staat geen eigen website. */
	const PARKED_PATTERNS = '/webserver is functioning normally|apache is functioning normally|welcome to the home of|to change this page, upload your website|this domain (name )?(is|has been) (registered|parked)|deze domeinnaam is (geregistreerd|gereserveerd)|domain (is )?parked|parkingcrew|sedoparking|bodis\.com|the site you were looking for couldn.t be found|site is created successfully|default page.{0,40}siteground|siteground.{0,80}default page|nginx!<\/h1>|future home of something quite cool/i';

	/** Antwoord van de website: code, eindadres, doorverwijzing in de pagina (meta refresh of JavaScript), parkeerpagina. */
	private static function http_result( $res ) {
		$h = array(
			'code'   => $res['code'],
			'final'  => $res['error'] ? '' : $res['url'],
			'error'  => $res['error'],
			'parked' => false,
		);
		if ( $res['error'] || '' === (string) $res['body'] ) {
			return $h;
		}
		$body = substr( (string) $res['body'], 0, 200000 );
		$url  = '';
		if ( preg_match( '/<meta[^>]+http-equiv=["\']?refresh["\']?[^>]*content=["\']?\s*\d+\s*;\s*url\s*=\s*["\']?([^"\'>\s]+)/i', $body, $m ) ) {
			$url = $m[1];
		} elseif ( strlen( $body ) < 5000 && preg_match( '/(?:window\.|document\.|top\.)?location(?:\.href)?\s*=\s*["\']([^"\']+)["\']|location\.replace\(\s*["\']([^"\']+)/i', $body, $m ) ) {
			$url = ! empty( $m[1] ) ? $m[1] : $m[2];
		}
		if ( $url && preg_match( '#^https?://#i', $url ) ) {
			$h['final'] = $url;
			$h['meta']  = true;
		} elseif ( strlen( $body ) < 30000 && preg_match( self::PARKED_PATTERNS, $body ) ) {
			$h['parked'] = true;
		}
		return $h;
	}

	/** Alleen registratie: door Frank zo ingesteld, of de server toont alleen een standaardpagina. */
	public static function is_registration_only( $it ) {
		if ( ! empty( $it['is_site'] ) ) {
			return false;
		}
		return 'registratie' === ( isset( $it['soort'] ) ? $it['soort'] : '' ) || ( ! empty( $it['http']['parked'] ) && ! self::redirect_target( $it ) );
	}

	public static function redirect_target( $it ) {
		if ( empty( $it['http']['final'] ) ) {
			return '';
		}
		$fh = FTWS_Util::bare_host( $it['http']['final'] );
		return $fh !== $it['domain'] ? $fh : '';
	}

	public static function render_text( $data ) {
		if ( empty( $data['items'] ) ) {
			return "DOMEINEN\nNog geen gegevens.\n";
		}
		$labels = FTWS_Hub::text_labels();
		$order  = array(
			'red'    => 0,
			'orange' => 1,
			'green'  => 2,
		);
		$items     = array_filter(
			$data['items'],
			function ( $it ) {
				return empty( $it['cancelled'] );
			}
		);
		$cancelled = count( $data['items'] ) - count( $items );
		uasort(
			$items,
			function ( $a, $b ) use ( $order ) {
				$d = $order[ $a['level'] ] - $order[ $b['level'] ];
				return 0 !== $d ? $d : strcmp( $a['domain'], $b['domain'] );
			}
		);
		$cnt = array(
			'red'    => 0,
			'orange' => 0,
			'green'  => 0,
		);
		foreach ( $items as $it ) {
			$cnt[ $it['level'] ]++;
		}

		$o   = array();
		$o[] = 'DOMEINEN';
		$o[] = 'Gecontroleerd: ' . wp_date( 'Y-m-d H:i', $data['generated_at'] ) . ' | Domeinen: ' . count( $items ) . ' | Rood: ' . $cnt['red'] . ' | Oranje: ' . $cnt['orange'] . ' | Groen: ' . $cnt['green'];
		if ( $cancelled ) {
			$o[] = 'Opgezegd bij WNed (niet in de lijst): ' . $cancelled;
		}
		foreach ( FTWS_Ftweb::price_log() as $c ) {
			if ( $c['time'] > time() - 7 * DAY_IN_SECONDS ) {
				$o[] = 'Inkoopprijs gewijzigd ' . wp_date( 'Y-m-d', $c['time'] ) . ': .' . $c['tld'] . ' ' . $c['soort'] . ' ' . FTWS_Ftweb::eur( $c['oud'] ) . ' naar ' . FTWS_Ftweb::eur( $c['nieuw'] );
			}
		}
		foreach ( $items as $it ) {
			$parts = array( 'hosting: ' . ( $it['hosting'] ? $it['hosting'] : '-' ), 'mail: ' . ( $it['mail'] ? $it['mail'] : '-' ), 'dns: ' . ( $it['dns'] ? $it['dns'] : '-' ) );
			$rt    = self::redirect_target( $it );
			if ( $rt ) {
				$parts[] = 'verwijst naar ' . $rt;
			}
			if ( isset( $it['expires']['days'] ) ) {
				$parts[] = 'verloopt over ' . $it['expires']['days'] . ' d';
			}
			$o[] = '[' . $labels[ $it['level'] ] . '] ' . $it['domain'] . ( $it['klant'] ? ' (' . $it['klant'] . ( ! empty( $it['klantnummer'] ) ? ' #' . $it['klantnummer'] : '' ) . ')' : '' ) . ' | ' . implode( ' | ', $parts );
			foreach ( $it['flags'] as $f ) {
				if ( 'info' !== $f['level'] ) {
					$o[] = '  - ' . $labels[ $f['level'] ] . ': ' . $f['text'];
				}
			}
		}
		return implode( "\n", $o ) . "\n";
	}
}
