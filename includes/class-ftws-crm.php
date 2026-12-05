<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notities/logboek per site en klantkaarten per klantnummer (alleen in de hub).
 */
class FTWS_CRM {

	const OPT_NOTES   = 'ftweb_status_notes';
	const OPT_CLIENTS = 'ftweb_status_clients';
	const NONCE       = 'ftws_notes';

	public static function init() {
		add_action( 'wp_ajax_ftws_note_add', array( __CLASS__, 'ajax_add' ) );
		add_action( 'wp_ajax_ftws_note_delete', array( __CLASS__, 'ajax_delete' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Notities                                                            */
	/* ------------------------------------------------------------------ */

	public static function notes() {
		$n = get_option( self::OPT_NOTES, array() );
		return is_array( $n ) ? $n : array();
	}

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! FTWS_Hub::enabled() || FTWS_Admin::hidden_for_current_user() ) {
			wp_send_json_error( 'Geen toegang', 403 );
		}
	}

	public static function ajax_add() {
		self::guard();
		$site = isset( $_POST['site'] ) ? sanitize_text_field( wp_unslash( $_POST['site'] ) ) : '';
		$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
		$min  = isset( $_POST['minutes'] ) ? max( 0, min( 6000, (int) $_POST['minutes'] ) ) : 0;
		$date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		if ( '' === $site || '' === trim( $text ) ) {
			wp_send_json_error( 'Site en tekst zijn verplicht', 400 );
		}
		$time = time();
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && wp_date( 'Y-m-d' ) !== $date ) {
			$dt   = DateTime::createFromFormat( 'Y-m-d H:i', $date . ' 12:00', wp_timezone() );
			$time = $dt ? $dt->getTimestamp() : $time;
		}
		$all            = self::notes();
		$entry          = array(
			'id'      => wp_generate_password( 10, false, false ),
			'time'    => $time,
			'user'    => wp_get_current_user()->display_name,
			'text'    => $text,
			'minutes' => $min,
		);
		$all[ $site ][] = $entry;
		usort(
			$all[ $site ],
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);
		update_option( self::OPT_NOTES, $all, false );
		wp_send_json_success( $all[ $site ] );
	}

	public static function ajax_delete() {
		self::guard();
		$site = isset( $_POST['site'] ) ? sanitize_text_field( wp_unslash( $_POST['site'] ) ) : '';
		$id   = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$all  = self::notes();
		if ( isset( $all[ $site ] ) ) {
			$all[ $site ] = array_values(
				array_filter(
					$all[ $site ],
					function ( $e ) use ( $id ) {
						return strtolower( $e['id'] ) !== $id;
					}
				)
			);
			update_option( self::OPT_NOTES, $all, false );
		}
		wp_send_json_success( isset( $all[ $site ] ) ? $all[ $site ] : array() );
	}

	/* ------------------------------------------------------------------ */
	/* Klantkaarten                                                        */
	/* ------------------------------------------------------------------ */

	public static function clients() {
		$c = get_option( self::OPT_CLIENTS, array() );
		return is_array( $c ) ? $c : array();
	}

	/** Regel: klantnummer | naam | contactpersoon | e-mail | telefoon | notitie | verwerkersovereenkomst */
	public static function parse_clients( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) {
				continue;
			}
			$p  = array_map( 'trim', explode( '|', $line ) );
			$nr = sanitize_text_field( $p[0] );
			if ( '' === $nr ) {
				continue;
			}
			$email      = isset( $p[3] ) ? self::clean_emails( $p[3] ) : '';
			$out[ $nr ] = array(
				'nr'      => $nr,
				'naam'    => isset( $p[1] ) ? sanitize_text_field( $p[1] ) : '',
				'contact' => isset( $p[2] ) ? sanitize_text_field( $p[2] ) : '',
				'email'   => $email,
				'tel'     => isset( $p[4] ) ? preg_replace( '/[^0-9+ ()-]/', '', $p[4] ) : '',
				'notitie' => isset( $p[5] ) ? sanitize_text_field( $p[5] ) : '',
				'avg'     => isset( $p[6] ) && in_array( strtolower( $p[6] ), array( 'ja', 'nee' ), true ) ? strtolower( $p[6] ) : '',
			);
		}
		uksort( $out, 'strnatcasecmp' );
		return $out;
	}

	/** Een of meer e-mailadressen (gescheiden door komma, puntkomma, slash of spatie), alleen geldige. */
	public static function clean_emails( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\s,;\/]+/', (string) $raw ) as $e ) {
			$e = sanitize_email( $e );
			if ( is_email( $e ) && ! in_array( $e, $out, true ) ) {
				$out[] = $e;
			}
		}
		return implode( ', ', $out );
	}

	public static function clients_text() {
		$lines = array();
		foreach ( self::clients() as $c ) {
			$lines[] = implode( ' | ', array( $c['nr'], $c['naam'], $c['contact'], $c['email'], $c['tel'], $c['notitie'], isset( $c['avg'] ) ? $c['avg'] : '' ) );
		}
		return implode( "\n", $lines );
	}
}
