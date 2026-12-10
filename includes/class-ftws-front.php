<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard op de voorkant, op een geheim adres (alleen op de hub).
 *
 * - /<geheim-adres>/ ingelogd: dashboard over het hele scherm.
 * - /<geheim-adres>/ uitgelogd: zet een toegangscookie en stuurt door naar het inlogscherm.
 * - wp-login.php zonder die cookie: 404. Zo ziet een bezoeker of bot nergens een inlogscherm.
 *   Wachtwoord-herstellinks uit de mail blijven werken. 2FA-plugins (zoals Two Factor) werken
 *   gewoon, want die gebruiken wp-login.php en de cookie is een uur geldig.
 *
 * Noodknop: define( 'FTWS_FRONT_OFF', true ); in wp-config.php zet dit helemaal uit.
 */
class FTWS_Front {

	const OPT        = 'ftweb_status_front';
	const COOKIE     = 'ftws_gate';
	const COOKIE_TTL = HOUR_IN_SECONDS;

	/** True terwijl het dashboard op de voorkant wordt opgebouwd (formulieren sturen dan terug naar de voorkant). */
	public static $rendering = false;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'route' ), 0 );
		add_action( 'login_init', array( __CLASS__, 'guard_login' ), 0 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
	}

	/** Sitenaam linksboven in de zwarte balk wijst naar het dashboard op de voorkant, plus een menu-item. */
	public static function admin_bar( $bar ) {
		if ( ! self::enabled() || ! current_user_can( 'manage_options' ) || FTWS_Admin::hidden_for_current_user() ) {
			return;
		}
		$node = $bar->get_node( 'site-name' );
		if ( $node ) {
			$node->href = self::url();
			$bar->add_node( (array) $node );
		}
		$bar->add_node(
			array(
				'parent' => 'site-name',
				'id'     => 'ftws-front',
				'title'  => 'FTWeb Status',
				'href'   => self::url(),
			)
		);
	}

	public static function cfg() {
		$c = get_option( self::OPT, array() );
		return array(
			'on'   => ! empty( $c['on'] ),
			'slug' => isset( $c['slug'] ) ? (string) $c['slug'] : '',
		);
	}

	public static function enabled() {
		if ( defined( 'FTWS_FRONT_OFF' ) && FTWS_FRONT_OFF ) {
			return false;
		}
		$c = self::cfg();
		return $c['on'] && '' !== $c['slug'] && FTWS_Hub::enabled();
	}

	public static function url() {
		$c = self::cfg();
		return home_url( '/' . $c['slug'] . '/' );
	}

	private static function random_slug() {
		$chars = 'abcdefghijkmnpqrstuvwxyz23456789';
		$out   = '';
		for ( $i = 0; $i < 28; $i++ ) {
			$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
			if ( 6 === $i % 7 && $i < 27 ) {
				$out .= '-';
			}
		}
		return $out;
	}

	public static function save( $on ) {
		$c       = self::cfg();
		$c['on'] = (bool) $on;
		if ( '' === $c['slug'] ) {
			$c['slug'] = self::random_slug();
		}
		update_option( self::OPT, $c, false );
	}

	public static function new_slug() {
		$c         = self::cfg();
		$c['slug'] = self::random_slug();
		update_option( self::OPT, $c, false );
	}

	private static function gate_value() {
		return hash_hmac( 'sha256', 'ftws-gate|' . self::cfg()['slug'], wp_salt( 'auth' ) );
	}

	private static function has_gate() {
		return isset( $_COOKIE[ self::COOKIE ] ) && hash_equals( self::gate_value(), (string) $_COOKIE[ self::COOKIE ] );
	}

	/** Pad van het verzoek, zonder de map van de site en zonder slashes. */
	private static function request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '' !== $home && '/' !== $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		return trim( rawurldecode( $path ), '/' );
	}

	public static function route() {
		if ( ! self::enabled() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin() ) {
			return;
		}
		$slug = self::cfg()['slug'];
		if ( self::request_path() !== $slug ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Referrer-Policy: no-referrer', true );

		if ( ! is_user_logged_in() ) {
			setcookie(
				self::COOKIE,
				self::gate_value(),
				array(
					'expires'  => time() + self::COOKIE_TTL,
					'path'     => '/',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		if ( ! current_user_can( 'manage_options' ) || FTWS_Admin::hidden_for_current_user() ) {
			self::not_found();
		}
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) && ! empty( $_POST['ftws_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			FTWS_Admin::handle_post(); // controleert nonce en rechten, stuurt terug en stopt
		}
		self::render();
		exit;
	}

	/** wp-login.php alleen via het geheime adres (of voor wie al is ingelogd, of met een herstellink uit de mail). */
	public static function guard_login() {
		if ( ! self::enabled() || is_user_logged_in() || self::has_gate() ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( in_array( $action, array( 'rp', 'resetpass', 'confirmaction', 'logout', 'postpass' ), true ) ) {
			return;
		}
		self::not_found();
	}

	private static function not_found() {
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html><head><meta name="robots" content="noindex,nofollow"><title>404</title></head><body><h1>Not Found</h1></body></html>';
		exit;
	}

	private static function render() {
		self::$rendering = true;
		$tab             = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overzicht'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs            = array(
			'overzicht'    => 'Domeinen & websites',
			'klanten'      => 'Klanten',
			'abonnementen' => 'Abonnementen',
			'rapporten'    => 'Rapporten',
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overzicht';
		}
		$user = wp_get_current_user();
		foreach ( array( 'dashicons', 'buttons', 'forms', 'common' ) as $h ) {
			wp_enqueue_style( $h );
		}
		wp_enqueue_style( 'ftws-hub', FTWS_URL . 'assets/hub.css', array(), FTWS_VERSION );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html>
<html lang="nl">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title>FTWeb Status</title>
	<?php wp_print_styles(); ?>
</head>
<body class="wp-core-ui ftws-front">
	<div class="ftws ftws-frontwrap">
		<header class="ftws-fronthead">
			<h1 class="ftws-h1"><span class="ftws-logo" aria-hidden="true"><i></i><i></i><i></i><i></i></span>FTWeb Status</h1>
			<div class="ftws-frontuser">
				<span class="ftws-muted"><?php echo esc_html( $user->display_name ); ?></span>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . FTWS_Admin::HUB_SLUG . '&tab=instellingen' ) ); ?>">Instellingen</a>
				<a class="button" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>">Uitloggen</a>
			</div>
		</header>
		<?php FTWS_Admin::notice(); ?>
		<nav class="nav-tab-wrapper">
			<?php foreach ( $tabs as $k => $label ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'tab', $k, self::url() ) ); ?>" class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php FTWS_Admin::render_hub_body( $tab ); ?>
	</div>
	<script>window.FTWS_DATA = <?php echo wp_json_encode( FTWS_Admin::payload(), JSON_HEX_TAG | JSON_HEX_AMP ); ?>;</script>
	<script src="<?php echo esc_url( FTWS_URL . 'assets/hub.js?ver=' . FTWS_VERSION ); ?>"></script>
</body>
</html>
		<?php
		self::$rendering = false;
	}

	/** Blok voor Instellingen in de hub. */
	public static function settings_block() {
		$c = self::cfg();
		?>
		<h2>Dashboard op de voorkant</h2>
		<p>Het dashboard over het hele scherm op een geheim adres. Uitgelogd zie je overal een foutpagina; alleen via het geheime adres kom je bij het inlogscherm. Gebruik daarnaast een 2FA-plugin (bijvoorbeeld Two Factor).</p>
		<?php if ( defined( 'FTWS_FRONT_OFF' ) && FTWS_FRONT_OFF ) : ?>
			<div class="notice notice-warning inline"><p>Staat uit via <code>FTWS_FRONT_OFF</code> in wp-config.php.</p></div>
		<?php endif; ?>
		<form method="post">
			<?php wp_nonce_field( 'ftws' ); ?>
			<input type="hidden" name="ftws_action" value="save_front">
			<p><label><input type="checkbox" name="front_on" value="1" <?php checked( $c['on'] ); ?>> Dashboard op de voorkant aanzetten en het inlogscherm verbergen</label></p>
			<p><button class="button button-primary">Opslaan</button></p>
		</form>
		<?php if ( '' !== $c['slug'] ) : ?>
			<p>Geheim adres: <input type="text" class="large-text code" readonly onclick="this.select()" value="<?php echo esc_attr( self::url() ); ?>"></p>
			<p class="description"><strong>Bewaar dit adres in je wachtwoordmanager.</strong> Kwijt of buitengesloten? Zet <code>define( 'FTWS_FRONT_OFF', true );</code> in wp-config.php (via Bestandsbeheer); dan werkt wp-login.php weer gewoon.</p>
			<?php self::new_slug_button(); ?>
		<?php endif; ?>
		<?php
	}

	private static function new_slug_button() {
		echo '<form method="post" class="ftws-inline" onsubmit="return confirm(\'Nieuw geheim adres maken? Het oude werkt dan niet meer.\')">';
		wp_nonce_field( 'ftws' );
		echo '<input type="hidden" name="ftws_action" value="new_front_slug"><button class="button">Nieuw geheim adres</button></form>';
	}
}
