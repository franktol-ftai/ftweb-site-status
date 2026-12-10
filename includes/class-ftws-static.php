<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Statische (niet-WordPress) sites: maakt het statusbestand ftweb-status.php aan
 * en verwerkt de rapporten ervan in de hub.
 */
class FTWS_Static {

	/** Versie waarin het statusbestand zelf voor het laatst veranderde. Alleen ophogen als file_contents() wijzigt. */
	const FILE_VERSION = '1.1.0';


	const OPT_MANIFESTS = 'ftweb_status_static_manifests';
	const FILE_NAME     = 'ftweb-status.php';

	/** Is deze hub-regel een statische site? (adres eindigt op een .php-bestand, de naam is vrij) */
	public static function is_static_url( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		return (bool) preg_match( '#/[^/]+\.php$#i', $path ) && false === stripos( $path, '/wp-' );
	}

	/** Basis-URL van een statische site (zonder het statusbestand). */
	public static function base_url( $url ) {
		return self::is_static_url( $url ) ? preg_replace( '#/[^/]+\.php$#i', '', $url ) : $url;
	}

	/**
	 * Inhoud van het statusbestand met de sleutel erin.
	 * Bewust losstaand en PHP 7.0-compatibel: draait zonder WordPress.
	 */
	public static function file_contents( $key ) {
		$tpl = <<<'PHP'
<?php
/**
 * FTWeb Site Status, statusbestand voor statische sites (versie %VERSION%).
 * Alleen-lezen: geeft de PHP-versie en een lijst van bestanden met hun controlegetal
 * aan de hub van FT Webdiensten. Wijzigt niets. Zonder juiste sleutel: 404.
 */
$ftws_key = '%KEY%';

$given = isset( $_SERVER['HTTP_X_FTWEB_KEY'] ) ? (string) $_SERVER['HTTP_X_FTWEB_KEY'] : '';
if ( '' === $given || ! hash_equals( $ftws_key, $given ) ) {
	http_response_code( 404 );
	exit;
}

@set_time_limit( 60 );
header( 'Content-Type: application/json; charset=utf-8' );
header( 'Cache-Control: no-store, max-age=0' );
header( 'X-Robots-Tag: noindex, nofollow' );

$root  = __DIR__;
$exts  = array( 'php', 'phtml', 'php5', 'php7', 'inc', 'htaccess', 'html', 'htm', 'js', 'user.ini' );
$skip  = array( '.git', 'node_modules', 'cgi-bin', 'logs', 'tmp', 'cache', '.well-known' );
$max   = 5000;
$files = array();
$trunc = false;

$it = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		function ( $f ) use ( $skip ) {
			return ! ( $f->isDir() && in_array( $f->getFilename(), $skip, true ) );
		}
	),
	RecursiveIteratorIterator::LEAVES_ONLY,
	RecursiveIteratorIterator::CATCH_GET_CHILD
);

foreach ( $it as $f ) {
	if ( ! $f->isFile() ) {
		continue;
	}
	$name = strtolower( $f->getFilename() );
	$ext  = '.htaccess' === $name ? 'htaccess' : ( '.user.ini' === $name ? 'user.ini' : strtolower( $f->getExtension() ) );
	if ( ! in_array( $ext, $exts, true ) || $f->getRealPath() === __FILE__ ) {
		continue;
	}
	if ( count( $files ) >= $max ) {
		$trunc = true;
		break;
	}
	$rel           = ltrim( str_replace( '\\', '/', substr( $f->getPathname(), strlen( $root ) ) ), '/' );
	$files[ $rel ] = array(
		'h' => $f->getSize() <= 3145728 ? substr( sha1_file( $f->getPathname() ), 0, 16 ) : 'groot-' . $f->getSize(),
		'm' => $f->getMTime(),
	);
}

echo json_encode(
	array(
		'type'         => 'static',
		'agent'        => '%VERSION%',
		'generated_at' => time(),
		'php_version'  => PHP_VERSION,
		'server'       => isset( $_SERVER['SERVER_SOFTWARE'] ) ? (string) $_SERVER['SERVER_SOFTWARE'] : '',
		'hostname'     => function_exists( 'gethostname' ) ? (string) @gethostname() : '',
		'file_count'   => count( $files ),
		'truncated'    => $trunc,
		'files'        => $files,
	)
);
PHP;
		return str_replace( array( '%KEY%', '%VERSION%' ), array( $key, FTWS_VERSION ), $tpl );
	}

	/**
	 * Verwerkt het antwoord van een statusbestand en vergelijkt met de vorige keer.
	 */
	public static function parse( $site, $res, $cfg ) {
		$base = self::base_url( $site['url'] );
		$out  = array(
			'url'    => $base,
			'cfg'    => $cfg,
			'type'   => 'static',
			'ok'     => false,
			'ssl'    => FTWS_Util::ssl_info( wp_parse_url( $base, PHP_URL_HOST ) ),
		);
		if ( $res['error'] ) {
			$out['error'] = $res['error'];
			return $out;
		}
		$body = json_decode( $res['body'], true );
		if ( 200 !== $res['code'] || ! is_array( $body ) || empty( $body['php_version'] ) ) {
			$out['error'] = 'HTTP ' . $res['code'] . ( 404 === $res['code'] ? ' (statusbestand ontbreekt of sleutel klopt niet)' : '' );
			return $out;
		}

		// Vergelijken met het vorige manifest.
		$all  = get_option( self::OPT_MANIFESTS, array() );
		$all  = is_array( $all ) ? $all : array();
		$id   = FTWS_Util::site_id( $base );
		$prev = isset( $all[ $id ] ) ? $all[ $id ] : null;
		$cur  = array();
		foreach ( (array) $body['files'] as $path => $f ) {
			$cur[ $path ] = $f['h'];
		}

		$changes = array(
			'new'      => array(),
			'changed'  => array(),
			'removed'  => array(),
			'baseline' => null === $prev,
		);
		if ( null !== $prev ) {
			foreach ( $cur as $path => $h ) {
				if ( ! isset( $prev[ $path ] ) ) {
					$changes['new'][] = $path;
				} elseif ( $prev[ $path ] !== $h ) {
					$changes['changed'][] = $path;
				}
			}
			foreach ( $prev as $path => $h ) {
				if ( ! isset( $cur[ $path ] ) ) {
					$changes['removed'][] = $path;
				}
			}
		}
		$all[ $id ] = $cur;
		update_option( self::OPT_MANIFESTS, $all, false );

		$recent = array();
		foreach ( (array) $body['files'] as $path => $f ) {
			$recent[ $path ] = (int) $f['m'];
		}
		arsort( $recent );

		unset( $body['files'] );
		$body['privacy']      = self::scan_home( $base );
		$body['changes']      = $changes;
		$body['recent_files'] = array_slice( $recent, 0, 10, true );
		$out['ok']            = true;
		$out['report']        = $body;
		return $out;
	}

	/**
	 * Homepage lezen en privacylink, cookiebanner en tracking herkennen.
	 * Zelfde vorm als het WordPress-rapport (page, cookie, tracking). Alleen een hint; jouw invoer gaat voor.
	 */
	public static function scan_home( $base ) {
		$res = wp_remote_get(
			trailingslashit( $base ),
			array(
				'timeout'     => 12,
				'redirection' => 3,
				'user-agent'  => 'FTWeb Site Status',
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$html = substr( (string) wp_remote_retrieve_body( $res ), 0, 600000 );
		$page = '';
		if ( preg_match_all( '/<a\s[^>]*href=["\']([^"\'#]+)["\']/i', $html, $m ) ) {
			foreach ( $m[1] as $href ) {
				if ( preg_match( '/privac|avg|gdpr/i', $href ) ) {
					$page = substr( $href, 0, 200 );
					break;
				}
			}
		}
		$cookie = array();
		$known  = array(
			'Complianz'      => '/complianz|cmplz/i',
			'Cookiebot'      => '/cookiebot/i',
			'CookieYes'      => '/cookieyes|cky-consent|cookie-law-info/i',
			'OneTrust'       => '/onetrust|optanon/i',
			'iubenda'        => '/iubenda/i',
			'Klaro'          => '/klaro(\.min)?\.js/i',
			'Cookie Consent' => '/cookieconsent(\.min)?\.(js|css)/i',
			'Usercentrics'   => '/usercentrics/i',
		);
		foreach ( $known as $name => $re ) {
			if ( preg_match( $re, $html ) ) {
				$cookie[] = $name;
			}
		}
		if ( ! $cookie && preg_match( '/src=["\'][^"\']*?([\w.-]*(consent|cookie)[\w.-]*\.js)/i', $html, $mm ) ) {
			$cookie[] = 'eigen script (' . $mm[1] . ')';
		}
		$tracking = array();
		$trk      = array(
			'Google Analytics/Tag Manager' => '/googletagmanager\.com|google-analytics\.com|gtag\(/i',
			'Meta Pixel'                   => '/connect\.facebook\.net|fbq\(/i',
			'Hotjar'                       => '/hotjar/i',
			'Matomo'                       => '/matomo|piwik/i',
			'Plausible'                    => '/plausible\.io/i',
			'LinkedIn Insight'             => '/snap\.licdn\.com/i',
		);
		foreach ( $trk as $name => $re ) {
			if ( preg_match( $re, $html ) ) {
				$tracking[] = $name;
			}
		}
		return array(
			'page'     => $page,
			'cookie'   => $cookie,
			'tracking' => $tracking,
			'bron'     => 'homepage',
		);
	}

	/** Signalen voor een statische site (aanvulling op SSL/bereikbaarheid in de hub). */
	public static function flags( $rep, $add ) {
		$c = $rep['changes'];
		if ( $c['baseline'] ) {
			$add( 'info', 'Eerste controle: ' . $rep['file_count'] . ' bestanden vastgelegd als uitgangspunt', 'bestanden' );
		}
		$php_like = function ( $p ) {
			return (bool) preg_match( '/\.(php\d?|phtml|inc)$|(^|\/)\.htaccess$|(^|\/)\.user\.ini$/i', $p );
		};
		$new_php = array_values( array_filter( $c['new'], $php_like ) );
		$chg_php = array_values( array_filter( $c['changed'], $php_like ) );
		$other   = array_values( array_diff( array_merge( $c['new'], $c['changed'] ), $new_php, $chg_php ) );

		if ( $new_php ) {
			$add( 'red', 'Nieuw PHP-bestand sinds de vorige controle (zelf geplaatst?): ' . self::short_list( $new_php ), 'bestanden' );
		}
		if ( $chg_php ) {
			$add( 'orange', 'PHP- of .htaccess-bestand gewijzigd (zelf gedaan?): ' . self::short_list( $chg_php ), 'bestanden' );
		}
		if ( $other ) {
			$add( 'info', count( $other ) . ' HTML/JS-bestand(en) nieuw of gewijzigd: ' . self::short_list( $other ), 'bestanden' );
		}
		if ( $c['removed'] ) {
			$add( 'info', count( $c['removed'] ) . ' bestand(en) verwijderd: ' . self::short_list( $c['removed'] ), 'bestanden' );
		}
		if ( ! empty( $rep['truncated'] ) ) {
			$add( 'info', 'Meer dan 5000 bestanden, niet alles gecontroleerd', 'bestanden' );
		}
		if ( version_compare( (string) $rep['agent'], self::FILE_VERSION, '<' ) ) {
			$add( 'info', 'Statusbestand is van versie ' . $rep['agent'] . ', download een nieuw exemplaar in de hub', 'eigen' );
		}
	}

	private static function short_list( $list ) {
		$shown = array_slice( $list, 0, 5 );
		return implode( ', ', $shown ) . ( count( $list ) > 5 ? ' en ' . ( count( $list ) - 5 ) . ' meer' : '' );
	}

	/** Download van het statusbestand (admin-post, alleen hub-beheerder). */
	public static function download() {
		if ( ! current_user_can( 'manage_options' ) || ! FTWS_Hub::enabled() || FTWS_Admin::hidden_for_current_user() ) {
			wp_die( 'Geen toegang.' );
		}
		check_admin_referer( 'ftws_static_file' );
		$key = isset( $_GET['key'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['key'] ) ) : '';
		if ( strlen( $key ) < 32 ) {
			wp_die( 'Ongeldige sleutel.' );
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . self::FILE_NAME . '"' );
		echo self::file_contents( $key ); // phpcs:ignore WordPress.Security.EscapeOutput -- PHP-bestand als download.
		exit;
	}
}
