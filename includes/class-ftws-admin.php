<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activatie, instellingenpagina (elke site) en het dashboard (alleen op de hub).
 */
class FTWS_Admin {

	const SETTINGS_SLUG = 'ftweb-site-status';
	const HUB_SLUG      = 'ftweb-status-hub';
	const OPT_HIDE      = 'ftweb_status_hide';
	const OPT_OWNER     = 'ftweb_status_owner';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FTWS_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'all_plugins', array( __CLASS__, 'hide_from_list' ) );
		add_action( 'admin_post_ftws_static_file', array( 'FTWS_Static', 'download' ) );
		add_filter( 'site_transient_update_plugins', array( __CLASS__, 'hide_from_updates' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Verbergen voor andere beheerders                                    */
	/* ------------------------------------------------------------------ */

	/** Verborgen voor de huidige gebruiker? Alleen de eigenaar ziet de plugin. */
	public static function hidden_for_current_user() {
		if ( ! get_option( self::OPT_HIDE ) ) {
			return false;
		}
		$owner = (int) get_option( self::OPT_OWNER );
		$user  = get_current_user_id();
		return $owner && $user && $user !== $owner;
	}

	public static function hide_from_list( $plugins ) {
		if ( self::hidden_for_current_user() ) {
			unset( $plugins[ plugin_basename( FTWS_FILE ) ] );
		}
		return $plugins;
	}

	/**
	 * Ook geen updatemelding tonen aan andere beheerders. Alleen in het beheerscherm:
	 * automatische updates via cron (zonder ingelogde gebruiker) blijven gewoon werken.
	 */
	public static function hide_from_updates( $value ) {
		if ( is_object( $value ) && ! empty( $value->response ) && is_admin() && ! wp_doing_cron() && self::hidden_for_current_user() ) {
			unset( $value->response[ plugin_basename( FTWS_FILE ) ] );
		}
		return $value;
	}

	/* ------------------------------------------------------------------ */
	/* Activatie                                                           */
	/* ------------------------------------------------------------------ */

	public static function activate() {
		FTWS_Agent::key();
		// Wie de plugin activeert wordt eigenaar; voor andere beheerders standaard verborgen.
		if ( ! get_option( self::OPT_OWNER ) && get_current_user_id() ) {
			add_option( self::OPT_OWNER, get_current_user_id(), '', 'no' );
			add_option( self::OPT_HIDE, 1, '', 'no' );
		}
		if ( ! get_option( FTWS_Hub::OPT_KEY ) ) {
			add_option( FTWS_Hub::OPT_KEY, FTWS_Util::new_key(), '', 'no' );
		}
		if ( FTWS_Hub::enabled() ) {
			self::schedule();
		}
	}

	public static function deactivate() {
		self::unschedule();
	}

	public static function uninstall() {
		$opts = array(
			FTWS_Agent::OPT_KEY,
			FTWS_Agent::OPT_LAST_LOGIN,
			self::OPT_HIDE,
			self::OPT_OWNER,
			FTWS_Hub::OPT_ENABLED,
			FTWS_Hub::OPT_SITES,
			FTWS_Hub::OPT_KEY,
			FTWS_Hub::OPT_DATA,
			FTWS_Hub::OPT_SEEN,
			FTWS_Domains::OPT_LIST,
			FTWS_Domains::OPT_DATA,
			FTWS_Domains::OPT_RDAP,
			FTWS_Hub::OPT_ADMINS,
			FTWS_Static::OPT_MANIFESTS,
			FTWS_Alerts::OPT_EMAIL,
			FTWS_Alerts::OPT_NTFY,
			FTWS_Alerts::OPT_LOG,
			FTWS_Uptime::OPT_STATE,
			FTWS_CRM::OPT_NOTES,
			FTWS_CRM::OPT_CLIENTS,
			FTWS_CRM::OPT_SUBS,
		);
		foreach ( $opts as $o ) {
			delete_option( $o );
		}
		self::unschedule();
	}

	private static function next_time( $hhmm ) {
		$tz   = wp_timezone();
		$next = new DateTime( 'today ' . $hhmm, $tz );
		if ( $next->getTimestamp() <= time() ) {
			$next = new DateTime( 'tomorrow ' . $hhmm, $tz );
		}
		return $next->getTimestamp();
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( FTWS_Hub::CRON ) ) {
			wp_schedule_event( self::next_time( '06:00' ), 'daily', FTWS_Hub::CRON );
		}
		if ( ! wp_next_scheduled( FTWS_Domains::CRON ) ) {
			wp_schedule_event( self::next_time( '06:20' ), 'daily', FTWS_Domains::CRON );
		}
		FTWS_Uptime::schedule();
	}

	public static function unschedule() {
		foreach ( array( FTWS_Hub::CRON, FTWS_Hub::CRON_ONCE, FTWS_Domains::CRON, FTWS_Domains::CRON_ONCE, FTWS_Uptime::CRON ) as $h ) {
			wp_clear_scheduled_hook( $h );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Menu en assets                                                      */
	/* ------------------------------------------------------------------ */

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SETTINGS_SLUG ) ) . '">Instellingen</a>' );
		return $links;
	}

	public static function menu() {
		if ( FTWS_Hub::enabled() && ! wp_next_scheduled( FTWS_Uptime::CRON ) ) {
			FTWS_Uptime::schedule(); // na een update van een oudere versie
		}
		if ( self::hidden_for_current_user() ) {
			return;
		}
		add_options_page( 'FTWeb Site Status', 'FTWeb Site Status', 'manage_options', self::SETTINGS_SLUG, array( __CLASS__, 'render_settings' ) );
		if ( FTWS_Hub::enabled() ) {
			add_menu_page( 'FTWeb Status', 'FTWeb Status', 'manage_options', self::HUB_SLUG, array( __CLASS__, 'render_hub' ), 'dashicons-heart', 2 );
		}
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::HUB_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'ftws-hub', FTWS_URL . 'assets/hub.css', array(), FTWS_VERSION );
		wp_enqueue_script( 'ftws-hub', FTWS_URL . 'assets/hub.js', array(), FTWS_VERSION, true );
		wp_add_inline_script( 'ftws-hub', 'window.FTWS_DATA = ' . wp_json_encode( self::payload(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/** Gegevens voor hub.js (beheer en voorkant). */
	public static function payload() {
		$sites   = get_option( FTWS_Hub::OPT_DATA );
		$domains = FTWS_Domains::data();
		$payload = array(
			'sites'        => $sites ? FTWS_Hub::dashboard_rows( $sites ) : array(),
			'sitesTime'    => ! empty( $sites['generated_at'] ) ? wp_date( 'j M Y H:i', $sites['generated_at'] ) : '',
			'domains'      => $domains ? array_values( self::domain_rows( $domains ) ) : array(),
			'domainsTime'  => ! empty( $domains['generated_at'] ) ? wp_date( 'j M Y H:i', $domains['generated_at'] ) : '',
			'notes'        => FTWS_CRM::notes(),
			'subs'         => (object) FTWS_CRM::subs(),
			'clients'      => FTWS_Ftweb::apply_vok( FTWS_CRM::clients() ),
			'presets'      => FTWS_Ftweb::presets(),
			'uptimeTime'   => FTWS_Uptime::state()['checked_at'] ? wp_date( 'j M H:i', FTWS_Uptime::state()['checked_at'] ) : '',
			'incidents'    => array_slice( FTWS_Uptime::state()['incidents'], 0, 30 ),
			'ajax'         => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( FTWS_CRM::NONCE ),
			'editorNonce'  => wp_create_nonce( FTWS_Editor::NONCE ),
			'hubId'        => FTWS_Util::site_id( home_url() ),
			'siteConfig'   => FTWS_Hub::sites_config(),
			'domainConfig' => FTWS_Domains::config(),
			'hostingOptions' => FTWS_Hub::HOSTING_OPTIONS,
			'clientCounts' => self::client_counts(),
			'today'        => wp_date( 'Y-m-d' ),
		);
		return $payload;
	}

	private static function domain_rows( $data ) {
		$rows = array();
		foreach ( $data['items'] as $it ) {
			$rows[] = array(
				'domain'   => $it['domain'],
				'klant'    => $it['klant'],
				'klantnr'  => isset( $it['klantnummer'] ) ? $it['klantnummer'] : '',
				'level'    => $it['level'],
				'is_site'  => $it['is_site'],
				'hosting'  => $it['hosting'],
				'a'        => $it['a'],
				'www'      => $it['www'],
				'dns'      => $it['dns'],
				'ns'       => $it['ns'],
				'mail'     => $it['mail'],
				'mx'       => $it['mx'],
				'spf'      => $it['spf'] ? 'ja' : 'nee',
				'spf_raw'  => $it['spf'],
				'dmarc'    => $it['dmarc'] ? $it['dmarc'] : 'geen',
				'http'     => $it['http'],
				'redirect' => FTWS_Domains::redirect_target( $it ),
				'registratie' => FTWS_Domains::is_registration_only( $it ),
				'registrar'   => isset( $it['expires']['registrar'] ) ? $it['expires']['registrar'] : '',
				'reg_states'  => isset( $it['expires']['states'] ) ? $it['expires']['states'] : array(),
				'ssl_days' => isset( $it['ssl']['days_left'] ) ? $it['ssl']['days_left'] : null,
				'expires'  => isset( $it['expires']['days'] ) ? $it['expires']['days'] : ( isset( $it['expires']['status'] ) ? $it['expires']['status'] : '' ),
				'wned'     => isset( $it['wned'] ) ? $it['wned'] : null,
				'cancelled' => ! empty( $it['cancelled'] ),
				'inkoop'   => ! empty( $it['wned'] ) ? FTWS_Ftweb::price_for( $it['domain'] ) : null, // alleen bij domeinen die echt bij WNed staan
				'flags'    => $it['flags'],
			);
		}
		$order = array(
			'red'    => 0,
			'orange' => 1,
			'green'  => 2,
		);
		usort(
			$rows,
			function ( $a, $b ) use ( $order ) {
				$d = $order[ $a['level'] ] - $order[ $b['level'] ];
				return 0 !== $d ? $d : strcmp( $a['domain'], $b['domain'] );
			}
		);
		return $rows;
	}

	/* ------------------------------------------------------------------ */
	/* Formulieren                                                         */
	/* ------------------------------------------------------------------ */

	public static function handle_post() {
		if ( empty( $_POST['ftws_action'] ) || ! current_user_can( 'manage_options' ) || self::hidden_for_current_user() ) {
			return;
		}
		check_admin_referer( 'ftws' );
		$action = sanitize_key( wp_unslash( $_POST['ftws_action'] ) );
		if ( 0 === strpos( $action, 'report_' ) ) {
			FTWS_Report::handle_post( $action ); // stuurt zelf terug en stopt
		}
		$page   = self::SETTINGS_SLUG;
		$tab    = '';
		$msg    = '';

		switch ( $action ) {
			case 'new_site_key':
				update_option( FTWS_Agent::OPT_KEY, FTWS_Util::new_key(), false );
				$msg = 'site_key';
				break;

			case 'save_hide':
				$hide = ! empty( $_POST['hide_plugin'] );
				update_option( self::OPT_HIDE, $hide ? 1 : 0, false );
				if ( $hide ) {
					update_option( self::OPT_OWNER, get_current_user_id(), false );
				}
				$msg = 'saved';
				break;

			case 'toggle_hub':
				$on = ! empty( $_POST['hub_enabled'] );
				update_option( FTWS_Hub::OPT_ENABLED, $on ? 1 : 0 );
				if ( $on ) {
					self::schedule();
					$page = self::HUB_SLUG;
					$tab  = 'instellingen';
				} else {
					self::unschedule();
				}
				$msg = 'saved';
				break;

			case 'save_sites':
				update_option( FTWS_Hub::OPT_SITES, self::parse_sites( isset( $_POST['sites'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sites'] ) ) : '' ), false );
				FTWS_Hub::refresh(); // direct controleren, zodat nieuwe sites meteen zichtbaar zijn
				$page = self::HUB_SLUG;
				$tab  = 'overzicht';
				$msg  = 'saved_checked';
				break;

			case 'save_domains':
				update_option( FTWS_Domains::OPT_LIST, self::parse_domains( isset( $_POST['domains'] ) ? sanitize_textarea_field( wp_unslash( $_POST['domains'] ) ) : '' ), false );
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = 'saved';
				break;

			case 'save_alerts':
				$email = isset( $_POST['alert_email'] ) ? sanitize_email( wp_unslash( $_POST['alert_email'] ) ) : '';
				update_option( FTWS_Alerts::OPT_EMAIL, is_email( $email ) ? $email : '', false );
				update_option( FTWS_Alerts::OPT_NTFY, isset( $_POST['ntfy_topic'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', wp_unslash( $_POST['ntfy_topic'] ) ) : '', false );
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = 'saved';
				break;

			case 'test_alert':
				$via  = FTWS_Alerts::send( 'Testmelding', 'Dit is een testmelding van je FTWeb Status-hub. Werkt prima!' );
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = $via ? 'test_ok' : 'test_fail';
				break;

			case 'add_domains':
				$add  = self::parse_domains( isset( $_POST['domains'] ) ? sanitize_textarea_field( wp_unslash( $_POST['domains'] ) ) : '' );
				$list = array();
				foreach ( FTWS_Domains::config() as $d ) {
					$list[ $d['domain'] ] = $d;
				}
				foreach ( $add as $d ) {
					if ( ! isset( $list[ $d['domain'] ] ) ) {
						$list[ $d['domain'] ] = $d;
					}
				}
				ksort( $list );
				update_option( FTWS_Domains::OPT_LIST, array_values( $list ), false );
				$page = self::HUB_SLUG;
				$tab  = 'overzicht';
				$msg  = 'saved';
				break;

			case 'save_clients':
				update_option( FTWS_CRM::OPT_CLIENTS, FTWS_CRM::parse_clients( isset( $_POST['clients'] ) ? sanitize_textarea_field( wp_unslash( $_POST['clients'] ) ) : '' ), false );
				$page = self::HUB_SLUG;
				$tab  = 'klanten';
				$msg  = 'saved';
				break;

			case 'check_uptime':
				FTWS_Uptime::check();
				$page = self::HUB_SLUG;
				$tab  = 'overzicht';
				$msg  = 'refreshed';
				break;

			case 'refresh_sites':
				FTWS_Hub::refresh();
				$page = self::HUB_SLUG;
				$tab  = 'overzicht';
				$msg  = 'refreshed';
				break;

			case 'refresh_domains':
				FTWS_Domains::refresh();
				$page = self::HUB_SLUG;
				$tab  = 'overzicht';
				$msg  = 'refreshed';
				break;

			case 'save_ftweb':
				FTWS_Ftweb::save_cfg( isset( $_POST['ftweb_url'] ) ? wp_unslash( $_POST['ftweb_url'] ) : '', isset( $_POST['ftweb_key'] ) ? sanitize_text_field( wp_unslash( $_POST['ftweb_key'] ) ) : '' );
				FTWS_Ftweb::fetch( true );
				FTWS_Domains::schedule_background();
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = 'saved';
				break;

			case 'fetch_ftweb':
				FTWS_Ftweb::fetch( true );
				FTWS_Domains::schedule_background();
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = 'refreshed';
				break;

			case 'save_front':
				FTWS_Front::save( ! empty( $_POST['front_on'] ) );
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = 'saved';
				break;

			case 'new_front_slug':
				FTWS_Front::new_slug();
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = 'saved';
				break;

			case 'new_hub_key':
				update_option( FTWS_Hub::OPT_KEY, FTWS_Util::new_key(), false );
				$page = self::HUB_SLUG;
				$tab  = 'instellingen';
				$msg  = 'hub_key';
				break;
		}

		if ( ! empty( $_POST['ftws_back'] ) && self::HUB_SLUG === $page ) {
			$tab = sanitize_key( wp_unslash( $_POST['ftws_back'] ) );
		}
		$args = array(
			'page'     => $page,
			'ftws_msg' => $msg,
		);
		if ( $tab ) {
			$args['tab'] = $tab;
		}
		$base = self::HUB_SLUG === $page ? admin_url( 'admin.php' ) : admin_url( 'options-general.php' );
		if ( ! empty( $_POST['ftws_front'] ) && FTWS_Front::enabled() && self::HUB_SLUG === $page ) {
			unset( $args['page'] );
			$base = FTWS_Front::url();
		}
		wp_safe_redirect( add_query_arg( $args, $base ) );
		exit;
	}

	/**
	 * Regel: https://site.nl | sleutel | hosting | klant | klantnummer | contract | cookies | privacypagina
	 * Het oude formaat zonder klantnummer (contract op plek 5) wordt herkend.
	 */
	private static function parse_sites( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) {
				continue;
			}
			$p = array_map( 'trim', explode( '|', $line ) );
			if ( count( $p ) < 2 || '' === $p[1] ) {
				continue;
			}
			$url = esc_url_raw( false === strpos( $p[0], '://' ) ? 'https://' . $p[0] : $p[0], array( 'https', 'http' ) );
			if ( ! $url ) {
				continue;
			}
			$old_format = 5 === count( $p ) && in_array( strtolower( $p[4] ), array( 'ja', 'nee' ), true );
			$klantnr    = $old_format ? '' : ( isset( $p[4] ) ? sanitize_text_field( $p[4] ) : '' );
			$contract   = strtolower( $old_format ? $p[4] : ( isset( $p[5] ) ? $p[5] : '' ) );
			$out[]      = array(
				'url'         => untrailingslashit( $url ),
				'key'         => sanitize_text_field( $p[1] ),
				'hosting'     => isset( $p[2] ) ? sanitize_text_field( $p[2] ) : '',
				'klant'       => isset( $p[3] ) ? sanitize_text_field( $p[3] ) : '',
				'klantnummer' => $klantnr,
				'contract'    => in_array( $contract, array( 'ja', 'nee' ), true ) ? $contract : '',
				'cookies'     => isset( $p[6] ) && in_array( strtolower( $p[6] ), array( 'ja', 'nee', 'cookiewall' ), true ) ? strtolower( $p[6] ) : '',
				'privacy'     => isset( $p[7] ) && in_array( strtolower( $p[7] ), array( 'ja', 'nee' ), true ) ? strtolower( $p[7] ) : '',
			);
		}
		// Velden die niet in de tekstregel staan (advies) behouden.
		$old = array();
		foreach ( FTWS_Hub::sites_config() as $s ) {
			$old[ FTWS_Util::site_id( FTWS_Static::base_url( $s['url'] ) ) ] = $s;
		}
		foreach ( $out as $i => $s ) {
			$id = FTWS_Util::site_id( FTWS_Static::base_url( $s['url'] ) );
			if ( ! empty( $old[ $id ]['advies'] ) ) {
				$out[ $i ]['advies'] = $old[ $id ]['advies'];
			}
		}
		return $out;
	}

	/** Regel: domein.nl | klant | klantnummer */
	private static function parse_domains( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) {
				continue;
			}
			$p = array_map( 'trim', explode( '|', $line ) );
			$d = FTWS_Util::bare_host( $p[0] );
			if ( ! preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $d ) ) {
				continue;
			}
			$out[ $d ] = array(
				'domain'      => $d,
				'klant'       => isset( $p[1] ) ? sanitize_text_field( $p[1] ) : '',
				'klantnummer' => isset( $p[2] ) ? sanitize_text_field( $p[2] ) : '',
			);
		}
		return array_values( $out );
	}

	private static function button( $action, $label, $class = 'button', $back = '' ) {
		echo '<form method="post" class="ftws-inline">';
		wp_nonce_field( 'ftws' );
		if ( FTWS_Front::$rendering ) {
			echo '<input type="hidden" name="ftws_front" value="1">';
		}
		if ( $back ) {
			echo '<input type="hidden" name="ftws_back" value="' . esc_attr( $back ) . '">';
		}
		echo '<input type="hidden" name="ftws_action" value="' . esc_attr( $action ) . '"><button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	public static function notice() {
		$msgs = array(
			'site_key'  => 'Nieuwe sitesleutel aangemaakt. Werk de regel in de hub bij.',
			'hub_key'   => 'Nieuwe hub-sleutel aangemaakt. Geef Claude de nieuwe link.',
			'saved'     => 'Opgeslagen.',
			'saved_checked' => 'Opgeslagen en alle websites gecontroleerd.',
			'refreshed' => 'Ververst.',
			'test_ok'   => 'Testmelding verstuurd. Controleer je mail en (als ingesteld) je telefoon.',
			'test_fail' => 'Testmelding kon niet worden verstuurd. Controleer het e-mailadres en de mailinstellingen van deze site.',
		);
		$m = isset( $_GET['ftws_msg'] ) ? sanitize_key( wp_unslash( $_GET['ftws_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $msgs[ $m ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msgs[ $m ] ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Instellingen (elke site)                                            */
	/* ------------------------------------------------------------------ */

	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) || self::hidden_for_current_user() ) {
			return;
		}
		$owner = get_userdata( (int) get_option( self::OPT_OWNER ) );
		?>
		<div class="wrap">
			<h1>FTWeb Site Status</h1>
			<?php self::notice(); ?>
			<p>Deze plugin geeft alleen informatie aan de hub en kan op deze site niets wijzigen.</p>

			<h2>Regel voor de hub</h2>
			<p>Plak deze regel in de hub bij <em>Websites</em>. Vul daarachter eventueel hosting, klant, klantnummer en contract aan.</p>
			<p><input type="text" class="large-text code" readonly onclick="this.select()" value="<?php echo esc_attr( home_url() . ' | ' . FTWS_Agent::key() . ' |  |  |  | ' ); ?>"></p>
			<?php self::button( 'new_site_key', 'Nieuwe sleutel maken' ); ?>

			<hr>
			<h2>Zichtbaarheid</h2>
			<form method="post">
				<?php wp_nonce_field( 'ftws' ); ?>
				<input type="hidden" name="ftws_action" value="save_hide">
				<p><label><input type="checkbox" name="hide_plugin" value="1" <?php checked( (bool) get_option( self::OPT_HIDE ) ); ?>> Verberg deze plugin voor andere beheerders</label></p>
				<p class="description">
					<?php if ( get_option( self::OPT_HIDE ) && $owner ) : ?>
						Alleen zichtbaar voor <strong><?php echo esc_html( $owner->user_login ); ?></strong>. Andere beheerders zien de plugin niet in hun lijst en kunnen hem niet uitzetten.
					<?php else : ?>
						Bij opslaan word jij (<?php echo esc_html( wp_get_current_user()->user_login ); ?>) de enige die de plugin ziet. Updates blijven gewoon automatisch werken.
					<?php endif; ?>
				</p>
				<p><button class="button">Opslaan</button></p>
			</form>

			<hr>
			<h2>Hub</h2>
			<form method="post">
				<?php wp_nonce_field( 'ftws' ); ?>
				<input type="hidden" name="ftws_action" value="toggle_hub">
				<p><label><input type="checkbox" name="hub_enabled" value="1" <?php checked( FTWS_Hub::enabled() ); ?>> Deze site is de centrale hub (alleen aanzetten op je beheer-subdomein)</label></p>
				<p><button class="button">Opslaan</button></p>
			</form>
			<?php if ( FTWS_Hub::enabled() ) : ?>
				<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::HUB_SLUG ) ); ?>">Naar het dashboard</a></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Hub-dashboard                                                       */
	/* ------------------------------------------------------------------ */

	public static function render_hub() {
		if ( ! current_user_can( 'manage_options' ) || self::hidden_for_current_user() ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overzicht'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( in_array( $tab, array( 'websites', 'domeinen' ), true ) ) {
			$tab = 'overzicht'; // oude tabbladen (tot 1.1.x)
		}
		$tabs = array(
			'overzicht'    => 'Domeinen & websites',
			'klanten'      => 'Klanten',
			'abonnementen' => 'Abonnementen',
			'rapporten'    => 'Rapporten',
			'instellingen' => 'Instellingen',
		);
		?>
		<div class="wrap ftws">
			<h1 class="ftws-h1"><span class="ftws-logo" aria-hidden="true"><i></i><i></i><i></i><i></i></span>FTWeb Status</h1>
			<?php self::notice(); ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::HUB_SLUG . '&tab=' . $k ) ); ?>" class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php self::render_hub_body( $tab ); ?>
		</div>
		<?php
	}

	/** Inhoud van een tabblad. Ook gebruikt door het dashboard op de voorkant. */
	public static function render_hub_body( $tab ) {
		?>
			<?php if ( 'overzicht' === $tab ) : ?>
				<div id="ftws-stats" class="ftws-tiles"></div>
				<div class="ftws-bar">
					<span id="ftws-overview-time" class="ftws-muted"></span>
					<?php self::button( 'refresh_sites', 'Websites controleren', 'button button-primary', 'overzicht' ); ?>
					<?php self::button( 'refresh_domains', 'Domeinen controleren', 'button', 'overzicht' ); ?>
					<button type="button" class="button button-primary" id="ftws-add-site">+ Website</button>
					<button type="button" class="button" id="ftws-add-domain">+ Domein</button>
					<?php self::button( 'check_uptime', 'Bereikbaarheid checken', 'button', 'overzicht' ); ?>
				</div>
				<div id="ftws-incidents"></div>
				<div id="ftws-overview"></div>
				<details class="ftws-bulk">
					<summary>Meerdere domeinen tegelijk toevoegen</summary>
					<form method="post">
						<?php wp_nonce_field( 'ftws' ); ?>
						<input type="hidden" name="ftws_action" value="add_domains">
						<?php echo FTWS_Front::$rendering ? '<input type="hidden" name="ftws_front" value="1">' : ''; ?>
						<p>Eén domein per regel. Bestaande domeinen blijven ongewijzigd. Klant koppelen doe je daarna per domein met Bewerken.</p>
						<textarea name="domains" rows="8" class="large-text code" placeholder="voorbeeld.nl&#10;anderdomein.com"></textarea>
						<p><button class="button button-primary">Domeinen toevoegen</button></p>
					</form>
				</details>
			<?php elseif ( 'abonnementen' === $tab ) : ?>
				<p class="ftws-muted">Alle abonnementen (excl. btw). Toevoegen of wijzigen doe je via Bewerken bij een website of domein.</p>
				<div id="ftws-subscriptions"></div>
			<?php elseif ( 'klanten' === $tab ) : ?>
				<?php self::render_clients(); ?>
			<?php elseif ( 'rapporten' === $tab ) : ?>
				<?php FTWS_Report::render_tab(); ?>
			<?php else : ?>
				<?php self::render_hub_settings(); ?>
			<?php endif; ?>
		<?php
	}

	private static function client_counts() {
		$count = array();
		foreach ( FTWS_Hub::sites_config() as $s ) {
			if ( ! empty( $s['klantnummer'] ) ) {
				$count[ $s['klantnummer'] ]['sites'] = ( isset( $count[ $s['klantnummer'] ]['sites'] ) ? $count[ $s['klantnummer'] ]['sites'] : 0 ) + 1;
			}
		}
		foreach ( FTWS_Domains::all_domains() as $d ) {
			if ( ! empty( $d['klantnummer'] ) ) {
				$count[ $d['klantnummer'] ]['domains'] = ( isset( $count[ $d['klantnummer'] ]['domains'] ) ? $count[ $d['klantnummer'] ]['domains'] : 0 ) + 1;
			}
		}
		return $count;
	}

	private static function render_clients() {
		?>
		<div class="ftws-bar">
			<button type="button" class="button button-primary" id="ftws-add-client">+ Klant toevoegen</button>
		</div>
		<div id="ftws-clients"></div>
		<?php
	}

	private static function render_hub_settings() {
		$sites   = FTWS_Hub::sites_config();
		$domains = FTWS_Domains::config();
		// rest_url() geeft /wp-json/... (of ?rest_route= zonder mooie permalinks). Dat pad staat in robots.txt van het verbergplugin open.
		$hub_url = add_query_arg( 'key', get_option( FTWS_Hub::OPT_KEY ), rest_url( FTWS_NS . '/hub' ) );
		$next_s  = wp_next_scheduled( FTWS_Hub::CRON );
		$next_d  = wp_next_scheduled( FTWS_Domains::CRON );
		?>
		<h2>Statische site toevoegen</h2>
		<p>Voor sites zonder WordPress. Vul het domein in, download het statusbestand en zet het via Bestandsbeheer of FTP in de hoofdmap van die site (naast index.html of index.php). Plak daarna de regel bij Websites hierboven. Elke download heeft een eigen sleutel.</p>
		<?php
		$skey = FTWS_Util::new_key();
		$surl = wp_nonce_url( admin_url( 'admin-post.php?action=ftws_static_file&key=' . $skey ), 'ftws_static_file' );
		?>
		<p><input type="text" id="ftws-static-domain" class="regular-text" placeholder="mkb-online.nu"></p>
		<p><input type="text" id="ftws-static-line" class="large-text code" readonly onclick="this.select()" data-key="<?php echo esc_attr( $skey ); ?>" value=""></p>
		<p><a class="button" href="<?php echo esc_url( $surl ); ?>">Download ftweb-status.php</a> <span class="ftws-muted">Download en regel horen bij elkaar: herlaad de pagina voor een nieuwe sleutel.</span></p>

		<?php FTWS_Front::settings_block(); ?>

		<h2>Koppeling met ftweb.nl</h2>
		<p>Haalt je domeinen bij WNed (met vervaldatum en automatisch verlengen), de akkoorden op de verwerkersovereenkomst en je abonnementsprijzen op van ftweb.nl. Adres en sleutel staan op ftweb.nl onder Instellingen &gt; FT Dashboard-koppeling. Elke ochtend vanzelf, bij de domeincheck.</p>
		<?php $fc = FTWS_Ftweb::cfg(); ?>
		<form method="post">
			<?php wp_nonce_field( 'ftws' ); ?>
			<input type="hidden" name="ftws_action" value="save_ftweb">
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="ftws-ftweb-url">Adres</label></th>
					<td><input type="url" id="ftws-ftweb-url" name="ftweb_url" class="large-text code" value="<?php echo esc_attr( $fc['url'] ); ?>" placeholder="https://ftweb.nl/wp-json/ftw/v1/dashboard"></td></tr>
				<tr><th scope="row"><label for="ftws-ftweb-key">Sleutel</label></th>
					<td><input type="password" id="ftws-ftweb-key" name="ftweb_key" class="regular-text code" value="<?php echo esc_attr( $fc['key'] ); ?>" autocomplete="off"></td></tr>
				<tr><th scope="row">Status</th><td><?php echo esc_html( FTWS_Ftweb::status_text() ); ?></td></tr>
			</table>
			<p><button class="button button-primary">Opslaan en ophalen</button></p>
		</form>
		<?php if ( FTWS_Ftweb::active() ) { self::button( 'fetch_ftweb', 'Nu opnieuw ophalen' ); } ?>
		<?php
		$plog = array_slice( FTWS_Ftweb::price_log(), 0, 10 );
		if ( $plog ) :
			?>
			<p><strong>Gewijzigde inkoopprijzen</strong></p>
			<ul class="ftws-log">
				<?php foreach ( $plog as $c ) : ?>
					<li><?php echo esc_html( wp_date( 'j M Y', $c['time'] ) . ' · .' . $c['tld'] . ' ' . $c['soort'] . ': ' . FTWS_Ftweb::eur( $c['oud'] ) . ' naar ' . FTWS_Ftweb::eur( $c['nieuw'] ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<h2>Meldingen</h2>
		<p>Bij een storing (2 mislukte checks op rij, elke 15 minuten), bij herstel en bij een nieuwe beheerder krijg je direct een melding.</p>
		<form method="post">
			<?php wp_nonce_field( 'ftws' ); ?>
			<input type="hidden" name="ftws_action" value="save_alerts">
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="ftws-alert-email">E-mail</label></th>
					<td><input type="email" id="ftws-alert-email" name="alert_email" class="regular-text" value="<?php echo esc_attr( get_option( FTWS_Alerts::OPT_EMAIL ) ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>"></td></tr>
				<tr><th scope="row"><label for="ftws-ntfy">Pushmelding (ntfy)</label></th>
					<td><input type="text" id="ftws-ntfy" name="ntfy_topic" class="regular-text code" value="<?php echo esc_attr( FTWS_Alerts::ntfy_topic() ); ?>" placeholder="<?php echo esc_attr( FTWS_Alerts::suggest_topic() ); ?>">
					<p class="description">Optioneel. Installeer de gratis app <strong>ntfy</strong> op je telefoon, abonneer je op dit onderwerp en vul het hier in. Gebruik een lastig te raden naam; de voorbeeldnaam is willekeurig gemaakt.</p></td></tr>
			</table>
			<p><button class="button button-primary">Meldingen opslaan</button></p>
		</form>
		<?php self::button( 'test_alert', 'Testmelding sturen' ); ?>
		<?php
		$log = array_slice( FTWS_Alerts::log(), 0, 8 );
		if ( $log ) :
			?>
			<p><strong>Laatste meldingen</strong></p>
			<ul class="ftws-log">
				<?php foreach ( $log as $l ) : ?>
					<li><?php echo esc_html( wp_date( 'j M H:i', $l['time'] ) . ' · ' . $l['title'] . ' · ' . ( $l['via'] ? implode( ' + ', $l['via'] ) : 'niet verstuurd' ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<h2>Geavanceerd</h2>
		<details class="ftws-bulk">
			<summary>Alles als tekst bewerken (voor veel wijzigingen tegelijk of als back-up)</summary>
		<h3>Websites</h3>
		<p>Eén site per regel: <code>https://site.nl | sleutel | hosting | klant | klantnummer | contract | cookies | privacypagina</code><br>
		Hosting: <?php echo wp_kses( '<code>' . implode( '</code>, <code>', array_map( 'esc_html', FTWS_Hub::HOSTING_OPTIONS ) ) . '</code>', array( 'code' => array() ) ); ?> (leeg = automatisch herkennen). Contract: <code>ja</code> of <code>nee</code>. Regels met <code>#</code> worden overgeslagen.<br>
		Statische site: gebruik als adres de URL van het statusbestand, bijv. <code>https://mkb-online.nu/ftweb-status.php</code> (zie hieronder).</p>
		<form method="post">
			<?php wp_nonce_field( 'ftws' ); ?>
			<input type="hidden" name="ftws_action" value="save_sites">
			<textarea name="sites" rows="14" class="large-text code" placeholder="https://garageroest.nl | abc123... | WNed | Garage Roest | ja"><?php
			foreach ( $sites as $s ) {
				echo esc_textarea( $s['url'] . ' | ' . $s['key'] . ' | ' . $s['hosting'] . ' | ' . $s['klant'] . ' | ' . ( isset( $s['klantnummer'] ) ? $s['klantnummer'] : '' ) . ' | ' . $s['contract'] . ' | ' . ( isset( $s['cookies'] ) ? $s['cookies'] : '' ) . ' | ' . ( isset( $s['privacy'] ) ? $s['privacy'] : '' ) ) . "\n";
			}
			?></textarea>
			<p><button class="button button-primary">Websites opslaan</button> <span class="ftws-muted"><?php echo count( $sites ); ?> sites</span></p>
		</form>

		<h3>Domeinen</h3>
		<p>Eén domein per regel, eventueel met klant en klantnummer: <code>domein.nl | klant | klantnummer</code>. De domeinen van je websites worden automatisch meegenomen.</p>
		<form method="post">
			<?php wp_nonce_field( 'ftws' ); ?>
			<input type="hidden" name="ftws_action" value="save_domains">
			<textarea name="domains" rows="14" class="large-text code" placeholder="voorbeeld.nl | Klantnaam"><?php
			foreach ( $domains as $d ) {
				$nr = isset( $d['klantnummer'] ) ? $d['klantnummer'] : '';
				echo esc_textarea( $d['domain'] . ( $d['klant'] || $nr ? ' | ' . $d['klant'] : '' ) . ( $nr ? ' | ' . $nr : '' ) ) . "\n";
			}
			?></textarea>
			<p><button class="button button-primary">Domeinen opslaan</button> <span class="ftws-muted"><?php echo count( $domains ); ?> domeinen</span></p>
		</form>

			<h3>Klanten</h3>
			<p><code>klantnummer | naam | contactpersoon | e-mail | telefoon | notitie | verwerkersovereenkomst</code></p>
			<form method="post">
				<?php wp_nonce_field( 'ftws' ); ?>
				<input type="hidden" name="ftws_action" value="save_clients">
				<textarea name="clients" rows="10" class="large-text code"><?php echo esc_textarea( FTWS_CRM::clients_text() ); ?></textarea>
				<p><button class="button">Klanten opslaan</button></p>
			</form>
		</details>

		<h2>Link voor Claude</h2>
		<p>Alleen-lezen overzicht in platte tekst. Houd deze link geheim; maak een nieuwe sleutel als hij ooit uitlekt.</p>
		<p><input type="text" class="large-text code" readonly onclick="this.select()" value="<?php echo esc_attr( $hub_url ); ?>"></p>
		<?php self::button( 'new_hub_key', 'Nieuwe hub-sleutel' ); ?>

		<h2>Planning</h2>
		<p>Websites: <?php echo $next_s ? esc_html( wp_date( 'j M Y H:i', $next_s ) ) : 'niet gepland'; ?> &nbsp;|&nbsp; Domeinen: <?php echo $next_d ? esc_html( wp_date( 'j M Y H:i', $next_d ) ) : 'niet gepland'; ?> (daarna dagelijks)</p>
		<p>Zodat dit ook draait zonder bezoekers: zet in SiteGround Site Tools &gt; Devs &gt; Cron Jobs een taak <strong>elke 15 minuten</strong> met dit commando:</p>
		<p><input type="text" class="large-text code" readonly onclick="this.select()" value="<?php echo esc_attr( 'php ' . ABSPATH . 'wp-cron.php >/dev/null 2>&1' ); ?>"></p>
		<p class="ftws-muted">En voeg in wp-config.php toe: <code>define( 'DISABLE_WP_CRON', true );</code></p>
		<?php
	}
}
