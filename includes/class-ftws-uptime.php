<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lichte bereikbaarheidscheck van alle sites, elke 15 minuten.
 * Melding na 2 mislukte checks op rij (ongeveer 15 tot 30 minuten), en bij herstel.
 */
class FTWS_Uptime {

	const OPT_STATE      = 'ftweb_status_uptime';
	const CRON           = 'ftweb_status_uptime_check';
	const INTERVAL       = 'ftws_15min';
	const FAILS_TO_ALERT = 2;

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::CRON, array( __CLASS__, 'check' ) );
	}

	public static function schedules( $s ) {
		$s[ self::INTERVAL ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Elke 15 minuten (FTWeb Status)',
		);
		return $s;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 60, self::INTERVAL, self::CRON );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON );
	}

	public static function state() {
		$s = get_option( self::OPT_STATE );
		if ( ! is_array( $s ) ) {
			$s = array();
		}
		return $s + array(
			'checked_at' => 0,
			'sites'      => array(),
			'incidents'  => array(),
		);
	}

	/** Alle te bewaken adressen: de hub zelf plus alle sites (statisch: de hoofdpagina). */
	private static function targets() {
		$t                                   = array();
		$t[ FTWS_Util::site_id( home_url() ) ] = home_url( '/' );
		foreach ( FTWS_Hub::sites_config() as $site ) {
			$base                                = FTWS_Static::base_url( $site['url'] );
			$t[ FTWS_Util::site_id( $base ) ] = trailingslashit( $base );
		}
		return $t;
	}

	public static function check() {
		if ( ! FTWS_Hub::enabled() ) {
			return;
		}
		$state   = self::state();
		$now     = time();
		$targets = self::targets();

		$reqs = array();
		foreach ( $targets as $id => $url ) {
			$reqs[ $id ] = array(
				'url'     => add_query_arg( 'ftws_uptime', $now, $url ),
				'headers' => array( 'Cache-Control' => 'no-cache' ),
			);
		}

		$results = array();
		foreach ( array_chunk( $reqs, 20, true ) as $batch ) {
			$results += FTWS_Util::multi_get( $batch, 15, true );
		}

		$sites = array();
		foreach ( $targets as $id => $url ) {
			$res  = $results[ $id ];
			$prev = isset( $state['sites'][ $id ] ) ? $state['sites'][ $id ] : array(
				'up'    => true,
				'fails' => 0,
				'since' => $now,
			);
			$ok   = ! $res['error'] && $res['code'] > 0 && $res['code'] < 500;
			$why  = $res['error'] ? $res['error'] : 'HTTP ' . $res['code'];
			$host = FTWS_Util::bare_host( $url );
			$cur  = array(
				'url'   => $url,
				'up'    => $prev['up'],
				'fails' => $ok ? 0 : (int) $prev['fails'] + 1,
				'since' => $prev['since'],
				'code'  => $res['code'],
				'error' => $ok ? '' : $why,
				'last'  => $now,
			);
			if ( ! $ok && 1 === $cur['fails'] ) {
				$cur['first_fail'] = $now;
			} elseif ( ! $ok && isset( $prev['first_fail'] ) ) {
				$cur['first_fail'] = $prev['first_fail'];
			}

			if ( ! $ok && $prev['up'] && $cur['fails'] >= self::FAILS_TO_ALERT ) {
				// Net plat gegaan.
				$cur['up']    = false;
				$cur['since'] = isset( $cur['first_fail'] ) ? $cur['first_fail'] : $now;
				array_unshift(
					$state['incidents'],
					array(
						'id'     => $id,
						'host'   => $host,
						'start'  => $cur['since'],
						'end'    => null,
						'reason' => $why,
					)
				);
				FTWS_Alerts::send( $host . ' is niet bereikbaar', $url . ' reageert niet sinds ' . wp_date( 'H:i', $cur['since'] ) . ' (' . $why . ').', 'high' );
			} elseif ( $ok && ! $prev['up'] ) {
				// Weer bereikbaar.
				$cur['up']    = true;
				$cur['since'] = $now;
				$mins         = (int) round( ( $now - $prev['since'] ) / 60 );
				foreach ( $state['incidents'] as $k => $inc ) {
					if ( $inc['id'] === $id && null === $inc['end'] ) {
						$state['incidents'][ $k ]['end'] = $now;
						break;
					}
				}
				FTWS_Alerts::send( $host . ' is weer bereikbaar', $url . ' werkt weer, na ongeveer ' . $mins . ' minuten storing.' );
			}
			$sites[ $id ] = $cur;
		}

		$state['sites']      = $sites;
		$state['checked_at'] = $now;
		$state['incidents']  = array_slice( $state['incidents'], 0, 100 );
		update_option( self::OPT_STATE, $state, false );
	}

	/** Storingen in de afgelopen periode, voor het tekstoverzicht. */
	public static function incidents_since( $since ) {
		$out = array();
		foreach ( self::state()['incidents'] as $inc ) {
			if ( null === $inc['end'] || $inc['end'] >= $since ) {
				$out[] = $inc;
			}
		}
		return $out;
	}

	public static function render_text() {
		$state = self::state();
		$o     = array( 'BEREIKBAARHEID' );
		$o[]   = 'Laatste check: ' . ( $state['checked_at'] ? wp_date( 'Y-m-d H:i', $state['checked_at'] ) : 'nog niet' ) . ' (elke 15 minuten)';
		$down  = array();
		foreach ( $state['sites'] as $s ) {
			if ( ! $s['up'] ) {
				$down[] = FTWS_Util::bare_host( $s['url'] ) . ' (sinds ' . wp_date( 'j M H:i', $s['since'] ) . ', ' . $s['error'] . ')';
			}
		}
		$o[] = $down ? 'NU PLAT: ' . implode( '; ', $down ) : 'Alle sites zijn nu bereikbaar.';
		$inc = self::incidents_since( time() - DAY_IN_SECONDS );
		if ( $inc ) {
			$o[] = 'Storingen afgelopen 24 uur:';
			foreach ( $inc as $i ) {
				$o[] = '  - ' . $i['host'] . ': ' . wp_date( 'j M H:i', $i['start'] ) . ' tot ' . ( $i['end'] ? wp_date( 'H:i', $i['end'] ) : 'nu' ) . ' (' . $i['reason'] . ')';
			}
		}
		return implode( "\n", $o ) . "\n";
	}
}
