<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cookies en diensten van derden per site.
 *
 * Leest de homepage en (als die er is) de contactpagina. Herkent diensten aan de broncode en kent per dienst
 * de cookies die die gewoonlijk plaatst. Cookies die de server zelf meestuurt (Set-Cookie) worden letterlijk gezien.
 * Cookies die pas in de browser via JavaScript ontstaan, kunnen niet gemeten worden: die worden per dienst genoemd.
 *
 * toestemming: 'ja' = toestemming nodig, 'mogelijk' = afhankelijk van de instellingen, 'nee' = niet nodig.
 */
class FTWS_Cookies {

	const SERVICES = array(
		// Statistiek.
		'ga'        => array( 'Google Analytics', 'statistiek', 'mogelijk', '_ga, _gid, _ga_*', '/google-analytics\.com|googletagmanager\.com\/gtag\/js|gtag\(\s*[\'"]config[\'"]\s*,\s*[\'"](G|UA)-/i' ),
		'gtm'       => array( 'Google Tag Manager', 'statistiek', 'mogelijk', 'afhankelijk van de tags', '/googletagmanager\.com\/gtm\.js|GTM-[A-Z0-9]{4,}/' ),
		'hotjar'    => array( 'Hotjar', 'statistiek', 'ja', '_hjSessionUser_*, _hjSession_*', '/static\.hotjar\.com|hotjar\.com\/c\/hotjar/i' ),
		'clarity'   => array( 'Microsoft Clarity', 'statistiek', 'ja', '_clck, _clsk, MUID', '/clarity\.ms\/tag/i' ),
		'matomo'    => array( 'Matomo', 'statistiek', 'mogelijk', '_pk_id, _pk_ses', '/matomo\.js|piwik\.js|_paq\.push/i' ),
		'plausible' => array( 'Plausible', 'statistiek', 'nee', 'geen cookies', '/plausible\.io\/js/i' ),
		// Marketing.
		'meta'      => array( 'Meta Pixel (Facebook)', 'marketing', 'ja', '_fbp, fr', '/connect\.facebook\.net\/[^"\']*fbevents|fbq\(\s*[\'"]init/i' ),
		'gads'      => array( 'Google Ads', 'marketing', 'ja', '_gcl_au, IDE, test_cookie', '/googleadservices\.com|googlesyndication\.com|doubleclick\.net|AW-\d{6,}/i' ),
		'linkedin'  => array( 'LinkedIn Insight', 'marketing', 'ja', 'li_sugr, bcookie, lidc, UserMatchHistory', '/snap\.licdn\.com|_linkedin_partner_id/i' ),
		'tiktok'    => array( 'TikTok Pixel', 'marketing', 'ja', '_ttp, _tt_enable_cookie', '/analytics\.tiktok\.com/i' ),
		'pinterest' => array( 'Pinterest Tag', 'marketing', 'ja', '_pin_unauth, _pinterest_ct_ua', '/s\.pinimg\.com\/ct\/core\.js|pintrk\(/i' ),
		'bing'      => array( 'Microsoft Ads (Bing)', 'marketing', 'ja', '_uetsid, _uetvid, MUID', '/bat\.bing\.com/i' ),
		'hubspot'   => array( 'HubSpot', 'marketing', 'ja', '__hstc, hubspotutk, __hssc', '/js\.hs-scripts\.com|js\.hsforms\.net|js\.hs-analytics\.net/i' ),
		// Ingesloten inhoud.
		'youtube'   => array( 'YouTube-video', 'ingesloten inhoud', 'ja', 'YSC, VISITOR_INFO1_LIVE, PREF', '/youtube\.com\/embed|youtube\.com\/iframe_api|youtu\.be\//i' ),
		'ytnc'      => array( 'YouTube-video (privacymodus)', 'ingesloten inhoud', 'mogelijk', 'pas bij afspelen', '/youtube-nocookie\.com\/embed/i' ),
		'vimeo'     => array( 'Vimeo-video', 'ingesloten inhoud', 'mogelijk', 'vuid', '/player\.vimeo\.com\/video/i' ),
		'maps'      => array( 'Google Maps', 'ingesloten inhoud', 'ja', 'NID en andere Google-cookies', '/google\.com\/maps\/embed|maps\.google\.[a-z.]+\/maps|maps\.googleapis\.com\/maps\/api\/js/i' ),
		'instagram' => array( 'Instagram-feed', 'ingesloten inhoud', 'ja', 'ig_did, csrftoken, mid', '/instagram\.com\/embed|cdninstagram\.com|instagram\.com\/p\/[^"\']+\/embed/i' ),
		'fbwidget'  => array( 'Facebook-widget', 'ingesloten inhoud', 'ja', 'fr, datr', '/facebook\.com\/plugins\/|connect\.facebook\.net\/[^"\']*sdk\.js/i' ),
		'twitter'   => array( 'X (Twitter)-widget', 'ingesloten inhoud', 'ja', 'guest_id, personalization_id', '/platform\.twitter\.com\/widgets\.js/i' ),
		'spotify'   => array( 'Spotify-speler', 'ingesloten inhoud', 'ja', 'sp_t, sp_landing', '/open\.spotify\.com\/embed/i' ),
		'calendly'  => array( 'Calendly', 'ingesloten inhoud', 'mogelijk', '__cf_bm, _calendly_session', '/assets\.calendly\.com|calendly\.com\/[a-z0-9_-]+["\'?]/i' ),
		// Functioneel.
		'recaptcha' => array( 'Google reCAPTCHA', 'functioneel', 'mogelijk', '_GRECAPTCHA', '/google\.com\/recaptcha|gstatic\.com\/recaptcha|grecaptcha/i' ),
		'turnstile' => array( 'Cloudflare Turnstile', 'functioneel', 'nee', 'geen of alleen technisch', '/challenges\.cloudflare\.com\/turnstile/i' ),
		'tawk'      => array( 'Tawk.to-chat', 'functioneel', 'mogelijk', 'TawkConnectionTime, twk_uuid_*', '/embed\.tawk\.to/i' ),
		'intercom'  => array( 'Intercom-chat', 'functioneel', 'mogelijk', 'intercom-id-*, intercom-session-*', '/widget\.intercom\.io|js\.intercomcdn\.com/i' ),
		'crisp'     => array( 'Crisp-chat', 'functioneel', 'mogelijk', 'crisp-client/*', '/client\.crisp\.chat/i' ),
		'zendesk'   => array( 'Zendesk-chat', 'functioneel', 'mogelijk', '__zlcmid', '/static\.zdassets\.com/i' ),
		// Geen cookies, wel een privacypunt.
		'gfonts'    => array( 'Google Fonts (van Google-servers)', 'privacy', 'nee', 'geen cookies, wel IP-adres naar Google', '/fonts\.googleapis\.com|fonts\.gstatic\.com/i' ),
	);

	/** Cookies die de server zelf meestuurt: herkenbare namen. */
	const OWN = array(
		'/^wordpress_test_cookie$|^wp-settings|^wordpress_logged_in|^wp_lang$/' => array( 'WordPress', 'functioneel' ),
		'/^woocommerce_|^wp_woocommerce_session|^wc_/'                           => array( 'WooCommerce', 'functioneel' ),
		'/^PHPSESSID$/'                                                          => array( 'PHP-sessie', 'functioneel' ),
		'/^pll_language$|^_icl_|^wp-wpml/'                                      => array( 'Taalkeuze', 'functioneel' ),
		'/^__cf_bm$|^__cflb$|^cf_clearance$/'                                   => array( 'Cloudflare', 'functioneel' ),
		'/^cmplz_|^complianz|^cookieyes|^CookieConsent$|^cookielawinfo/'        => array( 'Cookiemelding', 'functioneel' ),
		'/^_ga|^_gid$/'                                                          => array( 'Google Analytics', 'statistiek' ),
		'/^_fbp$/'                                                               => array( 'Meta Pixel', 'marketing' ),
	);

	const BANNERS = array(
		'Complianz'      => '/complianz|cmplz/i',
		'Cookiebot'      => '/cookiebot/i',
		'CookieYes'      => '/cookieyes|cky-consent|cookie-law-info/i',
		'OneTrust'       => '/onetrust|optanon/i',
		'iubenda'        => '/iubenda/i',
		'Klaro'          => '/klaro(\.min)?\.js/i',
		'Cookie Consent' => '/cookieconsent(\.min)?\.(js|css)/i',
		'Usercentrics'   => '/usercentrics/i',
		'Borlabs'        => '/borlabs-cookie/i',
		'Cookie Notice'  => '/cookie-notice/i',
		'Real Cookie Banner' => '/real-cookie-banner/i',
	);

	/** Banners in de HTML (ook een eigen consent-script). */
	public static function banners( $html ) {
		$out = array();
		foreach ( self::BANNERS as $name => $re ) {
			if ( preg_match( $re, $html ) ) {
				$out[] = $name;
			}
		}
		if ( ! $out && preg_match( '/src=["\'][^"\']*?([\w.-]*(consent|cookie)[\w.-]*\.js)/i', $html, $m ) ) {
			$out[] = 'eigen script (' . $m[1] . ')';
		}
		return $out;
	}

	/** Diensten in een stuk HTML. */
	public static function services( $html ) {
		$out = array();
		foreach ( self::SERVICES as $key => $s ) {
			if ( preg_match( $s[4], $html ) ) {
				$out[] = $key;
			}
		}
		// Privacymodus van YouTube telt niet dubbel.
		if ( in_array( 'ytnc', $out, true ) && in_array( 'youtube', $out, true ) && ! preg_match( '/youtube\.com\/embed/i', $html ) ) {
			$out = array_values( array_diff( $out, array( 'youtube' ) ) );
		}
		return $out;
	}

	/** Link naar de contactpagina op dezelfde site. */
	private static function contact_link( $html, $base ) {
		$host = wp_parse_url( $base, PHP_URL_HOST );
		if ( preg_match_all( '/<a\s[^>]*href=["\']([^"\'#]+)["\']/i', $html, $m ) ) {
			foreach ( $m[1] as $href ) {
				if ( ! preg_match( '/contact/i', $href ) || preg_match( '/^(mailto|tel):/i', $href ) ) {
					continue;
				}
				if ( 0 === strpos( $href, '/' ) && 0 !== strpos( $href, '//' ) ) {
					return untrailingslashit( $base ) . $href;
				}
				$h = wp_parse_url( $href, PHP_URL_HOST );
				if ( $h && preg_replace( '/^www\./', '', $h ) === preg_replace( '/^www\./', '', $host ) ) {
					return $href;
				}
			}
		}
		return '';
	}

	/**
	 * Een reeks sites scannen. $bases: id => basis-URL. Geeft id => resultaat.
	 * Resultaat: services (keys), own (Set-Cookie-namen), banners, pages (gelezen URL's), t.
	 */
	public static function scan( $bases ) {
		$out   = array();
		$homes = array();
		foreach ( $bases as $id => $b ) {
			$homes[ $id ] = array( 'url' => trailingslashit( $b ) );
		}
		$contact = array();
		foreach ( array_chunk( $homes, 10, true ) as $chunk ) {
			foreach ( FTWS_Util::multi_get( $chunk, 15, true ) as $id => $r ) {
				if ( $r['error'] || $r['code'] >= 400 || '' === $r['body'] ) {
					continue;
				}
				$html       = substr( $r['body'], 0, 800000 );
				$out[ $id ] = array(
					'services' => self::services( $html ),
					'own'      => isset( $r['cookies'] ) ? $r['cookies'] : array(),
					'banners'  => self::banners( $html ),
					'pages'    => array( $r['url'] ),
					't'        => time(),
				);
				$c = self::contact_link( $html, $bases[ $id ] );
				if ( $c ) {
					$contact[ $id ] = array( 'url' => $c );
				}
			}
		}
		foreach ( array_chunk( $contact, 10, true ) as $chunk ) {
			foreach ( FTWS_Util::multi_get( $chunk, 15, true ) as $id => $r ) {
				if ( $r['error'] || $r['code'] >= 400 || '' === $r['body'] ) {
					continue;
				}
				$html                    = substr( $r['body'], 0, 800000 );
				$out[ $id ]['services']  = array_values( array_unique( array_merge( $out[ $id ]['services'], self::services( $html ) ) ) );
				$out[ $id ]['own']       = array_values( array_unique( array_merge( $out[ $id ]['own'], isset( $r['cookies'] ) ? $r['cookies'] : array() ) ) );
				$out[ $id ]['banners']   = array_values( array_unique( array_merge( $out[ $id ]['banners'], self::banners( $html ) ) ) );
				$out[ $id ]['pages'][]   = $r['url'];
			}
		}
		return $out;
	}

	/** Uitgebreide lijst voor weergave: per dienst naam, soort, toestemming en cookies. */
	public static function describe( $scan ) {
		$list = array();
		foreach ( isset( $scan['services'] ) ? $scan['services'] : array() as $key ) {
			if ( isset( self::SERVICES[ $key ] ) ) {
				$s      = self::SERVICES[ $key ];
				$list[] = array(
					'key'     => $key,
					'name'    => $s[0],
					'cat'     => $s[1],
					'consent' => $s[2],
					'cookies' => $s[3],
				);
			}
		}
		$own = array();
		foreach ( isset( $scan['own'] ) ? $scan['own'] : array() as $n ) {
			$label = 'onbekend';
			$cat   = 'overig';
			foreach ( self::OWN as $re => $x ) {
				if ( preg_match( $re, $n ) ) {
					$label = $x[0];
					$cat   = $x[1];
					break;
				}
			}
			$own[] = array(
				'name'  => $n,
				'label' => $label,
				'cat'   => $cat,
			);
		}
		return array(
			'services' => $list,
			'own'      => $own,
			'banners'  => isset( $scan['banners'] ) ? $scan['banners'] : array(),
			'pages'    => isset( $scan['pages'] ) ? $scan['pages'] : array(),
			't'        => isset( $scan['t'] ) ? $scan['t'] : 0,
		);
	}

	/** Diensten waarvoor toestemming nodig is ('ja'), en die waarvoor het afhangt van de instellingen. */
	public static function needs_consent( $scan, $level = 'ja' ) {
		$out = array();
		foreach ( self::describe( $scan )['services'] as $s ) {
			if ( $s['consent'] === $level ) {
				$out[] = $s['name'];
			}
		}
		return $out;
	}
}
