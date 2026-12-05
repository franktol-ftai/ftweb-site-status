<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Directe meldingen vanuit de hub: e-mail en optioneel een pushmelding via ntfy.
 */
class FTWS_Alerts {

	const OPT_EMAIL = 'ftweb_status_alert_email';
	const OPT_NTFY  = 'ftweb_status_ntfy_topic';
	const OPT_LOG   = 'ftweb_status_alert_log';

	public static function email() {
		$e = (string) get_option( self::OPT_EMAIL );
		return is_email( $e ) ? $e : get_option( 'admin_email' );
	}

	/** ntfy-onderwerp (alleen letters, cijfers, - en _). */
	public static function ntfy_topic() {
		return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) get_option( self::OPT_NTFY ) );
	}

	public static function suggest_topic() {
		return 'ftweb-' . strtolower( wp_generate_password( 16, false, false ) );
	}

	/**
	 * Stuurt een melding. $priority: default of high.
	 */
	public static function send( $title, $message, $priority = 'default' ) {
		$sent = array();

		if ( wp_mail( self::email(), '[FTWeb Status] ' . $title, $message . "\n\n" . admin_url( 'admin.php?page=' . FTWS_Admin::HUB_SLUG ) ) ) {
			$sent[] = 'mail';
		}

		$topic = self::ntfy_topic();
		if ( $topic ) {
			$res = wp_remote_post(
				'https://ntfy.sh/' . $topic,
				array(
					'timeout' => 10,
					'headers' => array(
						'Title'    => self::ascii( $title ),
						'Priority' => 'high' === $priority ? 'high' : 'default',
						'Tags'     => 'high' === $priority ? 'rotating_light' : 'white_check_mark',
						'Click'    => admin_url( 'admin.php?page=' . FTWS_Admin::HUB_SLUG ),
					),
					'body'    => $message,
				)
			);
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$sent[] = 'push';
			}
		}

		$log = get_option( self::OPT_LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time'  => time(),
				'title' => $title,
				'via'   => $sent,
			)
		);
		update_option( self::OPT_LOG, array_slice( $log, 0, 50 ), false );
		return $sent;
	}

	/** HTTP-headers mogen geen bijzondere tekens bevatten. */
	private static function ascii( $text ) {
		return trim( preg_replace( '/[^\x20-\x7E]/', '', remove_accents( $text ) ) );
	}

	public static function log() {
		$log = get_option( self::OPT_LOG, array() );
		return is_array( $log ) ? $log : array();
	}
}
