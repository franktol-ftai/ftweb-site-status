<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gebeurtenissen per site: wat er tussen twee checks veranderd is (updates, nieuw SSL-certificaat, PHP-versie).
 * Bron voor "wat er deze maand gebeurde" in het maandrapport.
 */
class FTWS_History {

	const OPT      = 'ftweb_status_events';
	const KEEP     = 400; // dagen
	const MAX_SITE = 600;

	public static function all() {
		$e = get_option( self::OPT, array() );
		return is_array( $e ) ? $e : array();
	}

	/** Gebeurtenissen van één site (site_id) tussen $from en $to. */
	public static function for_site( $site_id, $from, $to ) {
		$all = self::all();
		$out = array();
		foreach ( isset( $all[ $site_id ] ) ? $all[ $site_id ] : array() as $e ) {
			if ( $e['t'] >= $from && $e['t'] < $to ) {
				$out[] = $e;
			}
		}
		return $out;
	}

	private static function versions( $list ) {
		$out = array();
		foreach ( (array) $list as $p ) {
			if ( ! empty( $p['slug'] ) && isset( $p['version'] ) ) {
				$out[ $p['slug'] ] = array(
					'name'    => isset( $p['name'] ) ? (string) $p['name'] : $p['slug'],
					'version' => (string) $p['version'],
				);
			}
		}
		return $out;
	}

	/** Oude en nieuwe check vergelijken en de verschillen opslaan. */
	public static function record( $old_sites, $new_sites ) {
		$old_by_id = array();
		foreach ( (array) $old_sites as $url => $r ) {
			$old_by_id[ FTWS_Util::site_id( FTWS_Static::base_url( $url ) ) ] = $r;
		}
		$all = self::all();
		$now = time();
		foreach ( (array) $new_sites as $url => $n ) {
			$id = FTWS_Util::site_id( FTWS_Static::base_url( $url ) );
			if ( empty( $n['ok'] ) || empty( $old_by_id[ $id ]['ok'] ) ) {
				continue;
			}
			$o    = $old_by_id[ $id ];
			$orep = isset( $o['report'] ) ? $o['report'] : array();
			$nrep = isset( $n['report'] ) ? $n['report'] : array();
			$ev   = array();
			$add  = function ( $type, $name, $from, $to ) use ( &$ev, $now ) {
				$ev[] = array(
					't'    => $now,
					'type' => $type,
					'name' => $name,
					'from' => (string) $from,
					'to'   => (string) $to,
				);
			};
			if ( ! empty( $orep['wp_version'] ) && ! empty( $nrep['wp_version'] ) && $orep['wp_version'] !== $nrep['wp_version'] ) {
				$add( 'core', 'WordPress', $orep['wp_version'], $nrep['wp_version'] );
			}
			if ( ! empty( $orep['php_version'] ) && ! empty( $nrep['php_version'] ) && FTWS_Util::minor( $orep['php_version'] ) !== FTWS_Util::minor( $nrep['php_version'] ) ) {
				$add( 'php', 'PHP', $orep['php_version'], $nrep['php_version'] );
			}
			foreach ( array( 'plugins' => 'plugin', 'themes' => 'theme' ) as $key => $type ) {
				$ov = self::versions( isset( $orep[ $key ] ) ? $orep[ $key ] : array() );
				$nv = self::versions( isset( $nrep[ $key ] ) ? $nrep[ $key ] : array() );
				foreach ( $nv as $slug => $x ) {
					if ( isset( $ov[ $slug ] ) && $ov[ $slug ]['version'] !== $x['version'] && version_compare( $x['version'], $ov[ $slug ]['version'], '>' ) ) {
						$add( $type, $x['name'], $ov[ $slug ]['version'], $x['version'] );
					}
				}
			}
			$ossl = isset( $o['ssl']['valid_to'] ) ? (int) $o['ssl']['valid_to'] : 0;
			$nssl = isset( $n['ssl']['valid_to'] ) ? (int) $n['ssl']['valid_to'] : 0;
			if ( $ossl && $nssl > $ossl + DAY_IN_SECONDS ) {
				$add( 'ssl', 'SSL-certificaat', wp_date( 'Y-m-d', $ossl ), wp_date( 'Y-m-d', $nssl ) );
			}
			if ( $ev ) {
				$all[ $id ] = array_merge( isset( $all[ $id ] ) ? $all[ $id ] : array(), $ev );
			}
		}
		$limit = $now - self::KEEP * DAY_IN_SECONDS;
		foreach ( $all as $id => $list ) {
			$list = array_values(
				array_filter(
					$list,
					function ( $e ) use ( $limit ) {
						return $e['t'] >= $limit;
					}
				)
			);
			$all[ $id ] = array_slice( $list, -self::MAX_SITE );
		}
		update_option( self::OPT, $all, false );
	}
}
