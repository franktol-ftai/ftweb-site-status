<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gedeelde hulpfuncties.
 */
class FTWS_Util {

	public static function new_key() {
		return wp_generate_password( 40, false, false );
	}

	public static function major( $v ) {
		$parts = explode( '.', (string) $v );
		return $parts[0];
	}

	public static function minor( $v ) {
		$parts = explode( '.', (string) $v );
		return $parts[0] . ( isset( $parts[1] ) ? '.' . $parts[1] : '' );
	}

	/** example.nl uit een URL of domein, zonder www. */
	public static function bare_host( $url ) {
		$url  = trim( strtolower( $url ) );
		$host = wp_parse_url( false === strpos( $url, '://' ) ? 'https://' . $url : $url, PHP_URL_HOST );
		$host = $host ? $host : $url;
		return preg_replace( '/^www\./', '', rtrim( $host, '.' ) );
	}

	/**
	 * Leest het SSL-certificaat van een host en controleert geldigheid en of de naam klopt.
	 */
	public static function ssl_info( $host, $timeout = 8 ) {
		if ( ! $host ) {
			return array( 'error' => 'ongeldige host' );
		}
		if ( ! function_exists( 'openssl_x509_parse' ) ) {
			return array( 'error' => 'openssl niet beschikbaar' );
		}
		$ctx    = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);
		$errno  = 0;
		$errstr = '';
		$fp     = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx ); // phpcs:ignore
		if ( ! $fp ) {
			return array( 'error' => $errstr ? $errstr : 'geen verbinding op poort 443' );
		}
		$params = stream_context_get_params( $fp );
		fclose( $fp ); // phpcs:ignore
		if ( empty( $params['options']['ssl']['peer_certificate'] ) ) {
			return array( 'error' => 'certificaat niet leesbaar' );
		}
		$info     = openssl_x509_parse( $params['options']['ssl']['peer_certificate'] );
		$valid_to = isset( $info['validTo_time_t'] ) ? (int) $info['validTo_time_t'] : 0;

		$names = array();
		if ( ! empty( $info['extensions']['subjectAltName'] ) ) {
			foreach ( explode( ',', $info['extensions']['subjectAltName'] ) as $san ) {
				$san = trim( $san );
				if ( 0 === stripos( $san, 'DNS:' ) ) {
					$names[] = strtolower( substr( $san, 4 ) );
				}
			}
		}
		if ( ! $names && ! empty( $info['subject']['CN'] ) ) {
			$names[] = strtolower( $info['subject']['CN'] );
		}

		return array(
			'valid_to'   => $valid_to,
			'days_left'  => (int) floor( ( $valid_to - time() ) / DAY_IN_SECONDS ),
			'issuer'     => isset( $info['issuer']['O'] ) ? $info['issuer']['O'] : ( isset( $info['issuer']['CN'] ) ? $info['issuer']['CN'] : '' ),
			'name_match' => self::cert_covers( $names, strtolower( $host ) ),
		);
	}

	private static function cert_covers( $names, $host ) {
		foreach ( $names as $n ) {
			if ( $n === $host ) {
				return true;
			}
			if ( 0 === strpos( $n, '*.' ) ) {
				$suffix = substr( $n, 1 ); // .example.nl
				$rest   = substr( $host, 0, -strlen( $suffix ) );
				if ( substr( $host, -strlen( $suffix ) ) === $suffix && '' !== $rest && false === strpos( $rest, '.' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Unieke sleutel voor een site: host plus eventuele poort, zonder www. */
	public static function site_id( $url ) {
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return self::bare_host( $url ) . ( $port ? ':' . $port : '' );
	}

	/** Klasse van de Requests-bibliotheek in WordPress (6.2+ of ouder). */
	public static function requests_class() {
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			return '\WpOrg\Requests\Requests';
		}
		if ( class_exists( 'Requests' ) ) {
			return 'Requests';
		}
		return null;
	}

	/**
	 * Voert meerdere GET-verzoeken parallel uit. Geeft per sleutel array( code, body, url, error ).
	 */
	/** Namen uit Set-Cookie-headers. */
	public static function cookie_names( $headers ) {
		$names = array();
		foreach ( (array) $headers as $h ) {
			$n = trim( strtok( (string) $h, '=' ) );
			if ( '' !== $n && strlen( $n ) < 80 ) {
				$names[ $n ] = true;
			}
		}
		return array_keys( $names );
	}

	public static function multi_get( $requests, $timeout = 25, $follow = false ) {
		$out   = array();
		$class = self::requests_class();
		$opts  = array(
			'timeout'          => $timeout,
			'connect_timeout'  => 10,
			'follow_redirects' => $follow,
			'redirects'        => 6,
			'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			'useragent'        => 'FTWeb-Status-Hub/' . FTWS_VERSION,
		);

		if ( $class ) {
			$list = array();
			foreach ( $requests as $k => $r ) {
				$list[ $k ] = array(
					'url'     => $r['url'],
					'headers' => isset( $r['headers'] ) ? $r['headers'] : array(),
					'type'    => 'GET',
				);
			}
			try {
				$responses = $class::request_multiple( $list, $opts );
				foreach ( $requests as $k => $r ) {
					$res = isset( $responses[ $k ] ) ? $responses[ $k ] : null;
					if ( is_object( $res ) && isset( $res->status_code ) && ! ( $res instanceof \Exception ) ) {
						$sc = array();
						foreach ( array_merge( isset( $res->history ) ? (array) $res->history : array(), array( $res ) ) as $hr ) {
							if ( isset( $hr->headers ) && is_object( $hr->headers ) && method_exists( $hr->headers, 'getValues' ) ) {
								$vals = $hr->headers->getValues( 'set-cookie' );
								$sc   = array_merge( $sc, is_array( $vals ) ? $vals : array() );
							}
						}
						$out[ $k ] = array(
							'code'    => (int) $res->status_code,
							'body'    => (string) $res->body,
							'url'     => (string) $res->url,
							'error'   => null,
							'cookies' => self::cookie_names( $sc ),
						);
					} else {
						$out[ $k ] = array(
							'code'  => 0,
							'body'  => '',
							'url'   => $r['url'],
							'error' => ( $res instanceof \Exception ) ? self::short_error( $res->getMessage() ) : 'geen antwoord',
						);
					}
				}
				return $out;
			} catch ( \Exception $e ) {
				$out = array(); // val terug op één voor één.
			}
		}

		foreach ( $requests as $k => $r ) {
			$res = wp_remote_get(
				$r['url'],
				array(
					'timeout'     => $timeout,
					'redirection' => $follow ? 6 : 0,
					'headers'     => isset( $r['headers'] ) ? $r['headers'] : array(),
					'user-agent'  => 'FTWeb-Status-Hub/' . FTWS_VERSION,
				)
			);
			if ( is_wp_error( $res ) ) {
				$out[ $k ] = array(
					'code'  => 0,
					'body'  => '',
					'url'   => $r['url'],
					'error' => self::short_error( $res->get_error_message() ),
				);
			} else {
				$sc = wp_remote_retrieve_header( $res, 'set-cookie' );
				$out[ $k ] = array(
					'code'    => (int) wp_remote_retrieve_response_code( $res ),
					'body'    => wp_remote_retrieve_body( $res ),
					'url'     => $r['url'],
					'error'   => null,
					'cookies' => self::cookie_names( is_array( $sc ) ? $sc : ( $sc ? array( $sc ) : array() ) ),
				);
			}
		}
		return $out;
	}

	public static function short_error( $msg ) {
		$msg = preg_replace( '/^(cURL error \d+: |\d+\s+)/', '', (string) $msg );
		return mb_substr( $msg, 0, 160 );
	}
}
