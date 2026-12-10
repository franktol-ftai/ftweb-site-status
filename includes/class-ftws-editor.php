<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formulieren in het dashboard: sites (met klantgegevens), klanten en domeinen opslaan via AJAX.
 */
class FTWS_Editor {

	const NONCE = 'ftws_editor';

	public static function init() {
		foreach ( array( 'site_save', 'site_delete', 'client_save', 'client_delete', 'domain_save', 'domain_delete' ) as $a ) {
			add_action( 'wp_ajax_ftws_' . $a, array( __CLASS__, $a ) );
		}
	}

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! FTWS_Hub::enabled() || FTWS_Admin::hidden_for_current_user() ) {
			wp_send_json_error( 'Geen toegang', 403 );
		}
	}

	private static function field( $name, $max = 200 ) {
		$v = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- guard() controleert de nonce.
		return mb_substr( str_replace( '|', '/', $v ), 0, $max );
	}

	private static function choice( $name, $allowed ) {
		$v = strtolower( self::field( $name ) );
		return in_array( $v, $allowed, true ) ? $v : '';
	}

	private static function norm_url( $url ) {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		if ( false === strpos( $url, '://' ) ) {
			$url = 'https://' . $url;
		}
		$url = esc_url_raw( $url, array( 'https', 'http' ) );
		return $url ? untrailingslashit( $url ) : '';
	}

	/** Klantgegevens uit het formulier opslaan (aanmaken of bijwerken). */
	private static function save_client_from_post( $nr, $old_nr = '' ) {
		$clients = FTWS_CRM::clients();
		$email   = FTWS_CRM::clean_emails( isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification -- guard() controleert de nonce.
		$client  = array(
			'nr'      => $nr,
			'naam'    => self::field( 'naam' ),
			'contact' => self::field( 'contact' ),
			'email'   => $email,
			'tel'     => preg_replace( '/[^0-9+ ()-]/', '', self::field( 'tel', 40 ) ),
			'notitie' => self::field( 'notitie', 500 ),
			'avg'     => self::choice( 'avg', array( 'ja', 'nee' ) ),
			'rapport' => self::choice( 'rapport', array( 'nee' ) ),
		);
		if ( $old_nr && $old_nr !== $nr ) {
			unset( $clients[ $old_nr ] );
			self::renumber( $old_nr, $nr );
		}
		$clients[ $nr ] = $client;
		uksort( $clients, 'strnatcasecmp' );
		update_option( FTWS_CRM::OPT_CLIENTS, $clients, false );
		return $client;
	}

	/** Klantnummer wijzigen in alle sites en domeinen. */
	private static function renumber( $old, $new ) {
		$sites = FTWS_Hub::sites_config();
		foreach ( $sites as $k => $s ) {
			if ( isset( $s['klantnummer'] ) && $s['klantnummer'] === $old ) {
				$sites[ $k ]['klantnummer'] = $new;
			}
		}
		update_option( FTWS_Hub::OPT_SITES, $sites, false );
		$domains = FTWS_Domains::config();
		foreach ( $domains as $k => $d ) {
			if ( isset( $d['klantnummer'] ) && $d['klantnummer'] === $old ) {
				$domains[ $k ]['klantnummer'] = $new;
			}
		}
		update_option( FTWS_Domains::OPT_LIST, $domains, false );
	}

	/* ------------------------------------------------------------------ */

	public static function site_save() {
		self::guard();
		$url      = self::norm_url( self::field( 'url', 300 ) );
		$original = self::norm_url( self::field( 'original', 300 ) );
		$key      = preg_replace( '/[^A-Za-z0-9]/', '', self::field( 'key', 100 ) );
		if ( ! $url ) {
			wp_send_json_error( 'Vul een geldig adres in.' );
		}
		if ( strlen( $key ) < 20 ) {
			wp_send_json_error( 'Vul de sleutel in (te vinden op de site onder Instellingen > FTWeb Site Status, of in het statusbestand).' );
		}

		$id    = FTWS_Util::site_id( FTWS_Static::base_url( $url ) );
		$oid   = $original ? FTWS_Util::site_id( FTWS_Static::base_url( $original ) ) : '';
		$sites = FTWS_Hub::sites_config();
		$pos   = null;
		foreach ( $sites as $k => $s ) {
			$sid = FTWS_Util::site_id( FTWS_Static::base_url( $s['url'] ) );
			if ( $sid === $id && $sid !== $oid ) {
				wp_send_json_error( 'Deze site staat al in de lijst.' );
			}
			if ( $oid && $sid === $oid ) {
				$pos = $k;
			}
		}

		$nr    = self::field( 'klantnummer', 40 );
		$naam  = self::field( 'naam' );
		$entry = array(
			'url'         => $url,
			'key'         => $key,
			'hosting'     => self::field( 'hosting', 40 ),
			'klant'       => $naam,
			'klantnummer' => $nr,
			'contract'    => self::choice( 'contract', array( 'ja', 'nee' ) ),
			'cookies'     => self::choice( 'cookies', array( 'ja', 'nee', 'cookiewall' ) ),
			'privacy'     => self::choice( 'privacy', array( 'ja', 'nee' ) ),
			'advies'      => self::choice( 'advies', array( 'nieuw' ) ),
		);
		if ( null === $pos ) {
			$sites[] = $entry;
		} else {
			$sites[ $pos ] = $entry;
		}
		update_option( FTWS_Hub::OPT_SITES, array_values( $sites ), false );

		if ( '' !== $nr ) {
			self::save_client_from_post( $nr );
		}
		if ( $original && $oid !== $id ) {
			FTWS_Hub::forget( $original );
		}
		if ( isset( $_POST['subs'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- guard() controleert de nonce.
			FTWS_CRM::save_subs(
				FTWS_Util::bare_host( FTWS_Static::base_url( $url ) ),
				FTWS_CRM::clean_subs( wp_unslash( $_POST['subs'] ) ), // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- clean_subs schoont op.
				$original ? FTWS_Util::bare_host( FTWS_Static::base_url( $original ) ) : ''
			);
		}
		FTWS_Hub::refresh( $url ); // alleen deze site controleren
		wp_send_json_success();
	}

	public static function site_delete() {
		self::guard();
		$original = self::norm_url( self::field( 'original', 300 ) );
		$oid      = FTWS_Util::site_id( FTWS_Static::base_url( $original ) );
		$sites    = array();
		foreach ( FTWS_Hub::sites_config() as $s ) {
			if ( FTWS_Util::site_id( FTWS_Static::base_url( $s['url'] ) ) !== $oid ) {
				$sites[] = $s;
			}
		}
		update_option( FTWS_Hub::OPT_SITES, $sites, false );
		FTWS_Hub::forget( $original );
		wp_send_json_success();
	}

	public static function client_save() {
		self::guard();
		$nr = self::field( 'klantnummer', 40 );
		if ( '' === $nr ) {
			wp_send_json_error( 'Vul een klantnummer in.' );
		}
		$old = self::field( 'original', 40 );
		if ( $old !== $nr && isset( FTWS_CRM::clients()[ $nr ] ) ) {
			wp_send_json_error( 'Klantnummer ' . $nr . ' bestaat al.' );
		}
		self::save_client_from_post( $nr, $old );
		wp_send_json_success();
	}

	public static function client_delete() {
		self::guard();
		$nr      = self::field( 'original', 40 );
		$clients = FTWS_CRM::clients();
		unset( $clients[ $nr ] );
		update_option( FTWS_CRM::OPT_CLIENTS, $clients, false );
		wp_send_json_success();
	}

	public static function domain_save() {
		self::guard();
		$d   = FTWS_Util::bare_host( self::field( 'domain' ) );
		$old = FTWS_Util::bare_host( self::field( 'original' ) );
		if ( ! preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $d ) ) {
			wp_send_json_error( 'Vul een geldig domein in, bijvoorbeeld voorbeeld.nl.' );
		}
		$list = array();
		foreach ( FTWS_Domains::config() as $row ) {
			$list[ $row['domain'] ] = $row;
		}
		if ( $d !== $old && isset( $list[ $d ] ) ) {
			wp_send_json_error( 'Dit domein staat al in de lijst.' );
		}
		if ( $old ) {
			unset( $list[ $old ] );
		}
		$nr         = self::field( 'klantnummer', 40 );
		$list[ $d ] = array(
			'domain'      => $d,
			'klant'       => self::field( 'naam' ),
			'klantnummer' => $nr,
			'soort'       => self::choice( 'soort', array( 'registratie' ) ),
		);
		ksort( $list );
		update_option( FTWS_Domains::OPT_LIST, array_values( $list ), false );
		if ( '' !== $nr && '' !== self::field( 'naam' ) ) {
			self::save_client_from_post( $nr );
		}
		if ( isset( $_POST['subs'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- guard() controleert de nonce.
			FTWS_CRM::save_subs( $d, FTWS_CRM::clean_subs( wp_unslash( $_POST['subs'] ) ), $old ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		}
		FTWS_Domains::schedule_background(); // nieuw of gewijzigd domein meteen laten controleren
		wp_send_json_success();
	}

	public static function domain_delete() {
		self::guard();
		$old  = FTWS_Util::bare_host( self::field( 'original' ) );
		$list = array();
		foreach ( FTWS_Domains::config() as $row ) {
			if ( $row['domain'] !== $old ) {
				$list[] = $row;
			}
		}
		update_option( FTWS_Domains::OPT_LIST, $list, false );
		wp_send_json_success();
	}
}
