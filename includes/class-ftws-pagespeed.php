<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Snelheid per site via Google PageSpeed Insights (mobiel en desktop).
 * Sleutel: Instellingen > Maandrapport, of define( 'FTWS_PSI_KEY', '...' ) in wp-config.php.
 * Metingen lopen in kleine porties via WP-cron, zodat er niets vastloopt.
 */
class FTWS_PageSpeed {

	const OPT_KEY   = 'ftweb_status_psi_key';
	const OPT_DATA  = 'ftweb_status_psi';
	const OPT_QUEUE = 'ftweb_status_psi_queue';
	const CRON      = 'ftweb_status_psi_run';
	const API       = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
	const KEEP      = 14; // metingen per site
	const PER_RUN   = 2;  // sites per cron-ronde

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'run' ) );
	}

	public static function key() {
		if ( defined( 'FTWS_PSI_KEY' ) && FTWS_PSI_KEY ) {
			return (string) FTWS_PSI_KEY;
		}
		return (string) get_option( self::OPT_KEY, '' );
	}

	public static function data() {
		$d = get_option( self::OPT_DATA, array() );
		return is_array( $d ) ? $d : array();
	}

	/** Laatste geslaagde meting van een site (met mobiele score), anders de laatste poging, of null. */
	public static function latest( $site_id ) {
		$d = self::data();
		if ( empty( $d[ $site_id ] ) ) {
			return null;
		}
		foreach ( array_reverse( $d[ $site_id ] ) as $m ) {
			if ( isset( $m['mobile']['score'] ) ) {
				return $m;
			}
		}
		return end( $d[ $site_id ] );
	}

	/** Allerlaatste poging, ook als die mislukt is. */
	public static function last_try( $site_id ) {
		$d = self::data();
		return ! empty( $d[ $site_id ] ) ? end( $d[ $site_id ] ) : null;
	}

	/** Meting rond een tijdstip (de laatste vóór $before), voor vergelijking met vorige maand. */
	public static function before( $site_id, $before ) {
		$d    = self::data();
		$best = null;
		foreach ( isset( $d[ $site_id ] ) ? $d[ $site_id ] : array() as $m ) {
			if ( $m['t'] < $before ) {
				$best = $m;
			}
		}
		return $best;
	}

	public static function queue() {
		$q = get_option( self::OPT_QUEUE, array() );
		return is_array( $q ) ? $q : array();
	}

	/** Alle websites (geen hub, alleen bereikbare) in de wachtrij zetten. */
	public static function queue_all() {
		if ( '' === self::key() ) {
			return 0;
		}
		$q = array();
		foreach ( FTWS_Hub::sites_config() as $site ) {
			$base             = FTWS_Static::base_url( $site['url'] );
			$q[ FTWS_Util::site_id( $base ) ] = trailingslashit( $base );
		}
		update_option( self::OPT_QUEUE, $q, false );
		self::schedule_next( 5 );
		return count( $q );
	}

	private static function schedule_next( $delay ) {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + $delay, self::CRON );
		}
	}

	public static function run() {
		$q = self::queue();
		if ( ! $q || '' === self::key() ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$batch = array_slice( $q, 0, self::PER_RUN, true );
		self::measure( $batch );
		$q = self::queue();
		update_option( self::OPT_QUEUE, $q, false );
		if ( $q ) {
			self::schedule_next( 20 );
		}
	}

	/**
	 * Meet een of meer sites nu meteen (mobiel en desktop tegelijk) en haalt ze uit de wachtrij.
	 * Gebruikt bij "Gegevens verversen" voor één klant, zodat je niet op WP-cron hoeft te wachten.
	 *
	 * @param array $batch site_id => url
	 */
	public static function measure( $batch ) {
		if ( ! $batch || '' === self::key() ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$reqs = array();
		foreach ( $batch as $id => $url ) {
			foreach ( array( 'mobile', 'desktop' ) as $s ) {
				$reqs[ $id . '|' . $s ] = array(
					'url' => add_query_arg(
						array(
							'url'      => rawurlencode( $url ),
							'strategy' => $s,
							'category' => 'performance',
							'locale'   => 'nl',
							'key'      => rawurlencode( self::key() ),
						),
						self::API
					),
				);
			}
		}
		$res  = FTWS_Util::multi_get( $reqs, 90, true );
		$data = self::data();
		$q    = self::queue();
		foreach ( $batch as $id => $url ) {
			$m = array(
				't'   => time(),
				'url' => $url,
			);
			foreach ( array( 'mobile', 'desktop' ) as $s ) {
				$m[ $s ] = self::parse( isset( $res[ $id . '|' . $s ] ) ? $res[ $id . '|' . $s ] : null );
			}
			$data[ $id ]   = isset( $data[ $id ] ) ? $data[ $id ] : array();
			$data[ $id ][] = $m;
			$data[ $id ]   = array_slice( $data[ $id ], -self::KEEP );
			unset( $q[ $id ] );
		}
		update_option( self::OPT_DATA, $data, false );
		update_option( self::OPT_QUEUE, $q, false );
	}

	private static function parse( $r ) {
		if ( ! $r || $r['error'] ) {
			return array( 'error' => $r ? FTWS_Util::short_error( $r['error'] ) : 'geen antwoord' );
		}
		$j = json_decode( $r['body'], true );
		if ( 200 !== (int) $r['code'] || empty( $j['lighthouseResult'] ) ) {
			$msg = isset( $j['error']['message'] ) ? $j['error']['message'] : 'HTTP ' . $r['code'];
			return array( 'error' => FTWS_Util::short_error( wp_strip_all_tags( $msg ) ) );
		}
		$lh  = $j['lighthouseResult'];
		$aud = isset( $lh['audits'] ) ? $lh['audits'] : array();
		$num = function ( $k ) use ( $aud ) {
			return isset( $aud[ $k ]['numericValue'] ) ? (float) $aud[ $k ]['numericValue'] : null;
		};
		return array(
			'score' => isset( $lh['categories']['performance']['score'] ) ? (int) round( 100 * $lh['categories']['performance']['score'] ) : null,
			'lcp'   => $num( 'largest-contentful-paint' ),
			'fcp'   => $num( 'first-contentful-paint' ),
			'tbt'   => $num( 'total-blocking-time' ),
			'cls'   => $num( 'cumulative-layout-shift' ),
			'si'    => $num( 'speed-index' ),
		);
	}

	public static function status_text() {
		if ( '' === self::key() ) {
			return 'Geen sleutel ingesteld.';
		}
		$q = count( self::queue() );
		$n = 0;
		$t = 0;
		foreach ( self::data() as $list ) {
			$last = end( $list );
			$n++;
			$t = max( $t, (int) $last['t'] );
		}
		return ( $q ? 'Bezig: nog ' . $q . ' site(s) in de wachtrij. ' : '' ) . ( $n ? $n . ' site(s) gemeten, laatst ' . wp_date( 'j M H:i', $t ) . '.' : 'Nog niets gemeten.' );
	}
}
