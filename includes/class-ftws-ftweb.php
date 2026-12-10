<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Koppeling met ftweb.nl (plugin FTWeb Dashboard-koppeling): domeinen bij WNed,
 * akkoorden op de verwerkersovereenkomst en abonnementsprijzen. Alleen lezen.
 */
class FTWS_Ftweb {

	const OPT_CFG  = 'ftweb_status_ftweb';
	const OPT_DATA = 'ftweb_status_ftweb_data';
	const OPT_PREV = 'ftweb_status_wned_prices_prev';
	const OPT_LOG  = 'ftweb_status_wned_price_log';

	/** Statusnummers van WNed. 4 = actief, 8 = opgezegd. Andere nummers: onbekend, geen alarm. */
	const WNED_STATES = array(
		'4' => 'actief',
		'8' => 'opgezegd',
	);

	public static function cfg() {
		$c = get_option( self::OPT_CFG, array() );
		return array(
			'url' => isset( $c['url'] ) ? (string) $c['url'] : '',
			'key' => isset( $c['key'] ) ? (string) $c['key'] : '',
		);
	}

	public static function active() {
		$c = self::cfg();
		return '' !== $c['url'] && '' !== $c['key'];
	}

	public static function save_cfg( $url, $key ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( $url && false === strpos( $url, '/wp-json/' ) && false === strpos( $url, 'rest_route=' ) ) {
			$url = trailingslashit( $url ) . 'wp-json/ftw/v1/dashboard';
		}
		update_option(
			self::OPT_CFG,
			array(
				'url' => $url,
				'key' => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $key ),
			),
			false
		);
	}

	public static function data() {
		$d = get_option( self::OPT_DATA );
		return is_array( $d ) ? $d : array();
	}

	/** Gegevens ophalen. $fresh: ftweb.nl vraagt WNed opnieuw in plaats van de cache van een uur te gebruiken. */
	public static function fetch( $fresh = false ) {
		if ( ! self::active() ) {
			return false;
		}
		$c   = self::cfg();
		$url = $fresh ? add_query_arg( 'vers', '1', $c['url'] ) : $c['url'];
		$res = wp_remote_get(
			$url,
			array(
				'timeout' => 25,
				'headers' => array(
					'X-FTWeb-Key' => $c['key'],
					'Accept'      => 'application/json',
				),
			)
		);
		$old  = self::data();
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$json = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $json ) ) {
			$err = is_wp_error( $res ) ? FTWS_Util::short_error( $res->get_error_message() ) : ( 401 === $code ? 'sleutel klopt niet' : 'HTTP ' . $code );
			update_option( self::OPT_DATA, array_merge( $old, array( 'error' => $err, 'tried' => time() ) ), false );
			return false;
		}
		update_option(
			self::OPT_DATA,
			array(
				'error'   => '',
				'tried'   => time(),
				'fetched' => time(),
				'versie'  => isset( $json['versie'] ) ? sanitize_text_field( $json['versie'] ) : '',
				'wned'    => isset( $json['wned'] ) && is_array( $json['wned'] ) ? $json['wned'] : array(),
				'vok'     => isset( $json['vok'] ) && is_array( $json['vok'] ) ? $json['vok'] : array(),
				'prijzen' => isset( $json['prijzen'] ) && is_array( $json['prijzen'] ) ? $json['prijzen'] : array(),
				'inkoop'  => isset( $json['inkoop'] ) && is_array( $json['inkoop'] ) ? $json['inkoop'] : ( isset( $old['inkoop'] ) ? $old['inkoop'] : array() ),
			),
			false
		);
		self::check_prices();
		return true;
	}

	/** Inkoopprijzen per extensie: extensie => array( registreren, verlengen, verhuizen ). */
	public static function prices() {
		$d = self::data();
		return ( isset( $d['inkoop']['status'] ) && 'ok' === $d['inkoop']['status'] && ! empty( $d['inkoop']['prijzen'] ) ) ? (array) $d['inkoop']['prijzen'] : array();
	}

	/** Verlengprijs voor een domein, op de langste passende extensie (co.uk voor uk). */
	public static function price_for( $domain ) {
		$p     = self::prices();
		$parts = explode( '.', strtolower( $domain ) );
		for ( $i = 1; $i < count( $parts ); $i++ ) {
			$tld = implode( '.', array_slice( $parts, $i ) );
			if ( isset( $p[ $tld ] ) ) {
				return array(
					'tld'       => $tld,
					'verlengen' => isset( $p[ $tld ]['verlengen'] ) ? $p[ $tld ]['verlengen'] : null,
				);
			}
		}
		return null;
	}

	/** Prijswijzigingen sinds de vorige keer melden en bewaren. De eerste keer alleen opslaan. */
	private static function check_prices() {
		$now = array();
		foreach ( self::prices() as $tld => $x ) {
			foreach ( array( 'registreren', 'verlengen', 'verhuizen' ) as $k ) {
				if ( isset( $x[ $k ] ) && null !== $x[ $k ] ) {
					$now[ $tld . '|' . $k ] = (float) $x[ $k ];
				}
			}
		}
		if ( ! $now ) {
			return;
		}
		$prev = get_option( self::OPT_PREV );
		update_option( self::OPT_PREV, $now, false );
		if ( ! is_array( $prev ) ) {
			return;
		}
		$changes = array();
		foreach ( $now as $k => $v ) {
			if ( isset( $prev[ $k ] ) && abs( $prev[ $k ] - $v ) > 0.001 ) {
				list( $tld, $soort ) = explode( '|', $k );
				$changes[]           = array(
					'time'  => time(),
					'tld'   => $tld,
					'soort' => $soort,
					'oud'   => $prev[ $k ],
					'nieuw' => $v,
				);
			}
		}
		if ( ! $changes ) {
			return;
		}
		$log = get_option( self::OPT_LOG, array() );
		$log = array_slice( array_merge( array_reverse( $changes ), is_array( $log ) ? $log : array() ), 0, 50 );
		update_option( self::OPT_LOG, $log, false );
		$lines = array();
		foreach ( $changes as $c ) {
			$lines[] = '.' . $c['tld'] . ' ' . $c['soort'] . ': ' . self::eur( $c['oud'] ) . ' naar ' . self::eur( $c['nieuw'] ) . ' per jaar (excl. btw)';
		}
		FTWS_Alerts::send( 'Inkoopprijs WNed gewijzigd', implode( "\n", $lines ) );
	}

	public static function eur( $v ) {
		return '€ ' . number_format( (float) $v, 2, ',', '.' );
	}

	public static function price_log() {
		$l = get_option( self::OPT_LOG, array() );
		return is_array( $l ) ? $l : array();
	}

	/** Domeinen bij WNed: domein => gegevens. */
	public static function wned_map() {
		$d   = self::data();
		$out = array();
		if ( ! empty( $d['wned']['domeinen'] ) ) {
			foreach ( $d['wned']['domeinen'] as $x ) {
				if ( ! empty( $x['domein'] ) ) {
					$st             = isset( $x['status'] ) ? (string) $x['status'] : '';
					$x['staat']     = isset( self::WNED_STATES[ $st ] ) ? self::WNED_STATES[ $st ] : '';
					// Volgens Frank verlengen alle actieve WNed-domeinen automatisch tot opzegging.
					if ( 'actief' === $x['staat'] && ! isset( $x['auto_renew'] ) ) {
						$x['auto_renew'] = true;
					}
					$out[ FTWS_Util::bare_host( $x['domein'] ) ] = $x;
				}
			}
		}
		return $out;
	}

	/** Prijzen voor de keuzelijst bij abonnementen. */
	public static function presets() {
		$d   = self::data();
		$out = array();
		foreach ( isset( $d['prijzen'] ) ? (array) $d['prijzen'] : array() as $p ) {
			if ( isset( $p['label'], $p['maand'] ) ) {
				$out[] = array(
					'type'  => in_array( $p['type'], FTWS_CRM::SUB_TYPES, true ) ? $p['type'] : 'overig',
					'label' => sanitize_text_field( $p['label'] ),
					'maand' => (float) $p['maand'],
				);
			}
		}
		return $out;
	}

	private static function norm( $s ) {
		$s = strtolower( remove_accents( (string) $s ) );
		$s = preg_replace( '/\b(b\.?v\.?|v\.?o\.?f\.?|vof|bv)\b/', '', $s );
		return preg_replace( '/[^a-z0-9]/', '', $s );
	}

	/** Uitnodiging of akkoord voor een klant, gezocht op e-mail en daarna op naam. Akkoord gaat voor. */
	public static function vok_for( $client ) {
		$d = self::data();
		if ( empty( $d['vok'] ) ) {
			return null;
		}
		$mails = array_filter( array_map( 'trim', explode( ',', strtolower( isset( $client['email'] ) ? $client['email'] : '' ) ) ) );
		$naam  = self::norm( isset( $client['naam'] ) ? $client['naam'] : '' );
		$best  = null;
		foreach ( $d['vok'] as $v ) {
			$hit = ( $v['email'] && in_array( strtolower( $v['email'] ), $mails, true ) )
				|| ( $naam && strlen( $naam ) > 3 && ( self::norm( $v['bedrijf'] ) === $naam || self::norm( $v['naam'] ) === $naam ) );
			if ( ! $hit || 'revoked' === $v['status'] ) {
				continue;
			}
			if ( ! $best || ( 'accepted' === $v['status'] && 'accepted' !== $best['status'] ) ) {
				$best = $v;
			}
		}
		return $best;
	}

	/** Vult de verwerkersovereenkomst aan vanuit ftweb.nl. Een handmatige keuze blijft staan, behalve 'leeg'. */
	public static function apply_vok( $clients ) {
		foreach ( $clients as $nr => $c ) {
			$v = self::vok_for( $c );
			if ( ! $v ) {
				continue;
			}
			if ( 'accepted' === $v['status'] && ! empty( $v['akkoord'] ) ) {
				$clients[ $nr ]['avg']       = 'ja';
				$clients[ $nr ]['avg_datum'] = wp_date( 'j-n-Y', (int) $v['akkoord'] );
				$clients[ $nr ]['avg_bron']  = 'ftweb.nl' . ( $v['versie'] ? ', versie ' . $v['versie'] : '' );
			} elseif ( empty( $c['avg'] ) || 'nee' === $c['avg'] ) {
				$clients[ $nr ]['avg_open'] = $v['uitgenodigd'] ? wp_date( 'j-n-Y', (int) $v['uitgenodigd'] ) : 'ja';
				$clients[ $nr ]['avg_link'] = isset( $v['link'] ) ? esc_url_raw( $v['link'] ) : '';
			}
		}
		return $clients;
	}

	/** Statusregel voor de instellingen. */
	public static function status_text() {
		if ( ! self::active() ) {
			return 'Niet ingesteld.';
		}
		$d = self::data();
		if ( empty( $d['tried'] ) ) {
			return 'Nog niet opgehaald.';
		}
		$t = array();
		if ( ! empty( $d['error'] ) ) {
			$t[] = 'Laatste poging ' . wp_date( 'j M H:i', $d['tried'] ) . ' mislukt: ' . $d['error'] . '.';
		}
		if ( ! empty( $d['fetched'] ) ) {
			$w   = isset( $d['wned'] ) ? $d['wned'] : array();
			$t[] = 'Opgehaald ' . wp_date( 'j M H:i', $d['fetched'] ) . ( ! empty( $d['versie'] ) ? ' (koppelplugin ' . $d['versie'] . ')' : '' ) . ': '
				. ( isset( $w['status'] ) && 'ok' === $w['status'] ? count( $w['domeinen'] ) . ' domeinen bij WNed' : 'WNed niet gelukt (' . ( isset( $w['foutcode'] ) ? $w['foutcode'] : '?' ) . ')' )
				. ', ' . count( self::prices() ) . ' inkoopprijzen'
				. ', ' . count( isset( $d['vok'] ) ? $d['vok'] : array() ) . ' verwerkersovereenkomsten, '
				. count( isset( $d['prijzen'] ) ? $d['prijzen'] : array() ) . ' prijzen.';
			if ( ! empty( $w['velden'] ) ) {
				$t[] = 'Velden van WNed: ' . implode( ', ', array_map( 'sanitize_text_field', $w['velden'] ) ) . '.';
			}
		}
		return implode( ' ', $t );
	}
}
