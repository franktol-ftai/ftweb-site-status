<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maandrapport "website health" per klant.
 *
 * Op de 1e van de maand: snelheid meten (PageSpeed) en daarna concepten maken voor de vorige maand.
 * Frank kijkt de concepten na (punten verbergen, persoonlijke noot) en verstuurt ze per klant of allemaal.
 * Verzenden via wp_mail; SMTP via constantes in wp-config.php (FTWS_SMTP_*), zie smtp().
 */
class FTWS_Report {

	const OPT_CFG     = 'ftweb_status_report_cfg';
	const OPT_REPORTS = 'ftweb_status_reports';
	const CRON_DAILY  = 'ftweb_status_report_daily';
	const CRON_MAKE   = 'ftweb_status_report_generate';
	const KEEP        = 13; // maanden

	const MONTHS = array( 1 => 'januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december' );

	public static function init() {
		add_action( self::CRON_DAILY, array( __CLASS__, 'daily' ) );
		add_action( self::CRON_MAKE, array( __CLASS__, 'generate_cron' ) );
		add_action( 'init', array( __CLASS__, 'ensure_cron' ) );
		if ( defined( 'FTWS_SMTP_HOST' ) && FTWS_SMTP_HOST ) {
			add_action( 'phpmailer_init', array( __CLASS__, 'smtp' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Instellingen                                                        */
	/* ------------------------------------------------------------------ */

	public static function cfg() {
		$c = get_option( self::OPT_CFG, array() );
		$c = is_array( $c ) ? $c : array();
		return $c + array(
			'from_name'  => 'FT Webdiensten',
			'from_email' => get_option( 'admin_email' ),
			'reply_to'   => '',
			'bcc'        => '1',
			'message'    => '',
			'intro'      => 'Hier is het maandelijkse rapport van je website. Ik houd je site elke dag in de gaten: of hij bereikbaar is, of alles veilig en up-to-date is en hoe snel hij laadt. Hieronder lees je wat er goed gaat, wat ik deze maand gedaan heb en waar nog winst zit.',
			'outro'      => 'Vragen over dit rapport, of wil je een van de punten laten oppakken? Beantwoord gewoon deze mail.',
			'signature'  => 'Frank Tol' . "\n" . 'FT Webdiensten · ftweb.nl',
		);
	}

	private static function save_cfg() {
		$c = self::cfg();
		foreach ( array( 'from_name', 'reply_to', 'signature', 'message', 'intro', 'outro' ) as $k ) {
			if ( isset( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$c[ $k ] = in_array( $k, array( 'message', 'intro', 'outro', 'signature' ), true )
					? sanitize_textarea_field( wp_unslash( $_POST[ $k ] ) ) // phpcs:ignore WordPress.Security.NonceVerification
					: sanitize_text_field( wp_unslash( $_POST[ $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
		}
		$c['reply_to']   = is_email( $c['reply_to'] ) ? $c['reply_to'] : '';
		$fe              = isset( $_POST['from_email'] ) ? sanitize_email( wp_unslash( $_POST['from_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$c['from_email'] = is_email( $fe ) ? $fe : $c['from_email'];
		$c['bcc']        = empty( $_POST['bcc'] ) ? '' : '1'; // phpcs:ignore WordPress.Security.NonceVerification
		update_option( self::OPT_CFG, $c, false );
		if ( isset( $_POST['psi_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			update_option( FTWS_PageSpeed::OPT_KEY, preg_replace( '/[^A-Za-z0-9_-]/', '', wp_unslash( $_POST['psi_key'] ) ), false ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}

	/** SMTP uit wp-config.php: FTWS_SMTP_HOST, FTWS_SMTP_PORT, FTWS_SMTP_USER, FTWS_SMTP_PASS, FTWS_SMTP_SECURE (tls/ssl). */
	public static function smtp( $phpmailer ) {
		$phpmailer->isSMTP();
		$phpmailer->Host       = FTWS_SMTP_HOST; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$phpmailer->Port       = defined( 'FTWS_SMTP_PORT' ) ? (int) FTWS_SMTP_PORT : 587; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$phpmailer->SMTPSecure = defined( 'FTWS_SMTP_SECURE' ) ? FTWS_SMTP_SECURE : 'tls'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		if ( defined( 'FTWS_SMTP_USER' ) && FTWS_SMTP_USER ) {
			$phpmailer->SMTPAuth = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$phpmailer->Username = FTWS_SMTP_USER; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$phpmailer->Password = defined( 'FTWS_SMTP_PASS' ) ? FTWS_SMTP_PASS : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
	}

	/* ------------------------------------------------------------------ */
	/* Planning                                                            */
	/* ------------------------------------------------------------------ */

	public static function ensure_cron() {
		if ( ! FTWS_Hub::enabled() || wp_next_scheduled( self::CRON_DAILY ) ) {
			return;
		}
		$t = new DateTime( 'tomorrow 05:30', wp_timezone() );
		wp_schedule_event( $t->getTimestamp(), 'daily', self::CRON_DAILY );
	}

	/** Elke ochtend: op de 1e snelheid meten en twee uur later de concepten maken. */
	public static function daily() {
		if ( '1' !== wp_date( 'j' ) || ! FTWS_Hub::enabled() ) {
			return;
		}
		FTWS_PageSpeed::queue_all();
		wp_schedule_single_event( time() + 2 * HOUR_IN_SECONDS, self::CRON_MAKE );
	}

	public static function generate_cron() {
		$p = self::prev_period();
		$n = self::generate( $p );
		if ( $n ) {
			FTWS_Alerts::send( 'Maandrapporten ' . self::period_label( $p ) . ' klaar om na te kijken', $n . ' concept(en) staan klaar in het dashboard onder Rapporten: ' . self::url( array( 'p' => $p ) ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Periode                                                             */
	/* ------------------------------------------------------------------ */

	public static function prev_period() {
		$d = new DateTime( 'first day of last month', wp_timezone() );
		return $d->format( 'Y-m' );
	}

	public static function range( $period ) {
		$start = DateTime::createFromFormat( 'Y-m-d H:i:s', $period . '-01 00:00:00', wp_timezone() );
		$end   = clone $start;
		$end->modify( '+1 month' );
		return array( $start->getTimestamp(), min( time(), $end->getTimestamp() ), $end->getTimestamp() );
	}

	public static function period_label( $period ) {
		list( $y, $m ) = array_map( 'intval', explode( '-', $period ) );
		return self::MONTHS[ $m ] . ' ' . $y;
	}

	/* ------------------------------------------------------------------ */
	/* Gegevens per klant                                                  */
	/* ------------------------------------------------------------------ */

	/** Klanten met minstens één website of domein, met hun sites en domeinen. */
	public static function client_map() {
		$data    = get_option( FTWS_Hub::OPT_DATA );
		$clients = FTWS_Ftweb::apply_vok( FTWS_CRM::clients() );
		$map     = array();
		foreach ( ! empty( $data['sites'] ) ? $data['sites'] : array() as $url => $s ) {
			if ( ! empty( $s['self'] ) ) {
				continue;
			}
			$nr = isset( $s['cfg']['klantnummer'] ) ? (string) $s['cfg']['klantnummer'] : '';
			if ( '' === $nr ) {
				continue;
			}
			$map[ $nr ]['sites'][ $url ] = $s;
		}
		foreach ( FTWS_Domains::all_domains() as $d => $x ) {
			$nr = isset( $x['klantnummer'] ) ? (string) $x['klantnummer'] : '';
			if ( '' !== $nr ) {
				$map[ $nr ]['domains'][] = $d;
			}
		}
		foreach ( $map as $nr => $m ) {
			$map[ $nr ] += array(
				'sites'   => array(),
				'domains' => array(),
			);
			$map[ $nr ]['client'] = isset( $clients[ $nr ] ) ? $clients[ $nr ] : array(
				'nr'   => $nr,
				'naam' => $nr,
			);
		}
		uksort( $map, 'strnatcasecmp' );
		return $map;
	}

	private static function fmt_minutes( $min ) {
		$min = (int) round( $min );
		if ( $min < 60 ) {
			return $min . ' min';
		}
		$h = intdiv( $min, 60 );
		$m = $min % 60;
		return $h . ' uur' . ( $m ? ' ' . $m . ' min' : '' );
	}

	private static function pct( $v ) {
		return number_format( $v, $v >= 99.995 ? 0 : 2, ',', '.' ) . '%';
	}

	/** Beschikbaarheid in de periode op basis van de storingen. */
	private static function uptime( $site_id, $from, $to ) {
		$down  = 0;
		$count = 0;
		foreach ( FTWS_Uptime::state()['incidents'] as $inc ) {
			if ( $inc['id'] !== $site_id ) {
				continue;
			}
			$s = max( $from, (int) $inc['start'] );
			$e = min( $to, $inc['end'] ? (int) $inc['end'] : time() );
			if ( $e > $s ) {
				$down += $e - $s;
				$count++;
			}
		}
		$len = max( 1, $to - $from );
		return array(
			'pct'       => max( 0, 100 * ( 1 - $down / $len ) ),
			'down_min'  => (int) round( $down / 60 ),
			'incidents' => $count,
		);
	}

	private static function domain_items() {
		$d = FTWS_Domains::data();
		return ! empty( $d['items'] ) ? $d['items'] : array();
	}

	/** Laagste onderhoudsprijs uit ftweb.nl, voor het aanbod. */
	/** Maandprijs van de Contentservice: een prijs op ftweb.nl met "content" in de naam, anders 19 euro. */
	private static function content_price() {
		$best = null;
		foreach ( FTWS_Ftweb::presets() as $p ) {
			if ( false !== stripos( $p['label'], 'content' ) && $p['maand'] > 0 && ( null === $best || $p['maand'] < $best ) ) {
				$best = $p['maand'];
			}
		}
		return null === $best ? 19.0 : $best;
	}

	/**
	 * Alle gegevens voor één klant en periode. Dit wordt als momentopname bij het concept bewaard,
	 * zodat het rapport niet verandert terwijl Frank het nakijkt.
	 */
	public static function build( $nr, $period ) {
		$map = self::client_map();
		if ( empty( $map[ $nr ] ) ) {
			return null;
		}
		$m                   = $map[ $nr ];
		$c                   = $m['client'];
		list( $from, $to )   = self::range( $period );
		$dom_items           = self::domain_items();
		$notes               = FTWS_CRM::notes();
		$out                 = array(
			'period'  => $period,
			'label'   => self::period_label( $period ),
			'client'  => array(
				'nr'      => $nr,
				'naam'    => isset( $c['naam'] ) ? $c['naam'] : $nr,
				'contact' => isset( $c['contact'] ) ? $c['contact'] : '',
				'email'   => isset( $c['email'] ) ? $c['email'] : '',
			),
			'sites'   => array(),
			'domains' => array(),
			'work'    => array(),
			'minutes' => 0,
			'points'  => array(),
			'internal' => array(),
		);
		$site_hosts = array();

		foreach ( $m['sites'] as $url => $s ) {
			$sid          = FTWS_Util::site_id( FTWS_Static::base_url( $url ) );
			$host         = FTWS_Util::bare_host( FTWS_Static::base_url( $url ) );
			$site_hosts[] = $host;
			$rep          = ! empty( $s['ok'] ) && ! empty( $s['report'] ) ? $s['report'] : array();
			$flags        = isset( $s['flags'] ) ? $s['flags'] : array();
			$dom          = isset( $dom_items[ $host ] ) ? $dom_items[ $host ] : null;
			$up           = self::uptime( $sid, $from, $to );
			$psi          = FTWS_PageSpeed::latest( $sid );
			$psi_prev     = $psi ? FTWS_PageSpeed::before( $sid, $psi['t'] - 20 * DAY_IN_SECONDS ) : null;
			$events       = FTWS_History::for_site( $sid, $from, $to );
			if ( $psi ) {
				$try   = FTWS_PageSpeed::last_try( $sid );
				$err_m = isset( $try['mobile']['error'] ) ? $try['mobile']['error'] : '';
				$line  = $host . ': snelheid gemeten op ' . wp_date( 'j M H:i', $psi['t'] ) . ' (mobiel ' . ( isset( $psi['mobile']['score'] ) ? $psi['mobile']['score'] : '-' ) . ', desktop ' . ( isset( $psi['desktop']['score'] ) ? $psi['desktop']['score'] : '-' ) . ').';
				if ( $err_m && $try['t'] > $psi['t'] ) {
					$line .= ' Nieuwere meting op ' . wp_date( 'j M H:i', $try['t'] ) . ' mislukt: ' . $err_m . '.';
				}
				$out['internal'][] = $line;
			} else {
				$out['internal'][] = $host . ': nog geen snelheidsmeting.';
			}
			$type         = isset( $s['type'] ) ? $s['type'] : 'wordpress';
			$cfg          = isset( $s['cfg'] ) ? $s['cfg'] : array();

			$site = array(
				'host'    => $host,
				'url'     => FTWS_Static::base_url( $url ),
				'type'    => $type,
				'uptime'  => $up,
				'ssl'     => ! empty( $s['ssl']['valid_to'] ) && ! empty( $s['ssl']['name_match'] ) ? (int) $s['ssl']['valid_to'] : 0,
				'wp'      => isset( $rep['wp_version'] ) ? $rep['wp_version'] : '',
				'php'     => isset( $rep['php_version'] ) ? $rep['php_version'] : '',
				'speed'   => $psi ? array(
					'mobile'      => isset( $psi['mobile']['score'] ) ? $psi['mobile']['score'] : null,
					'desktop'     => isset( $psi['desktop']['score'] ) ? $psi['desktop']['score'] : null,
					'lcp'         => isset( $psi['mobile']['lcp'] ) ? $psi['mobile']['lcp'] : null,
					'prev_mobile' => $psi_prev && isset( $psi_prev['mobile']['score'] ) ? $psi_prev['mobile']['score'] : null,
				) : null,
				'events'  => self::summarize_events( $events ),
				'good'    => array(),
				'aliases' => array(),
			);

			// Wat goed gaat.
			if ( $up['pct'] >= 99.5 ) {
				$site['good'][] = 'Je website was ' . self::pct( $up['pct'] ) . ' van de tijd bereikbaar. Ik controleer dat elk kwartier.';
			}
			$has = function ( $cat, $levels = array( 'red', 'orange' ) ) use ( $flags ) {
				foreach ( $flags as $f ) {
					if ( $f['cat'] === $cat && in_array( $f['level'], $levels, true ) ) {
						return $f;
					}
				}
				return null;
			};
			if ( $site['ssl'] && ! $has( 'ssl' ) ) {
				$site['good'][] = 'De beveiligde verbinding (https) is in orde.';
			}
			$pu = $rep ? self::pending_updates( $rep ) : null;
			if ( 'wordpress' === $type && $rep && ! $pu['open'] && ! $pu['blocked'] ) {
				$site['good'][] = 'WordPress' . ( $site['wp'] ? ' (' . $site['wp'] . ')' : '' ) . ', thema en plugins zijn bijgewerkt.';
			}
			if ( $site['php'] && ! $has( 'php' ) ) {
				$site['good'][] = 'De server draait op PHP ' . FTWS_Util::minor( $site['php'] ) . ', een versie die nog volledig wordt ondersteund.';
			}
			$p_cookie = ! empty( $rep['privacy']['cookie'] ) || in_array( isset( $cfg['cookies'] ) ? $cfg['cookies'] : '', array( 'ja', 'cookiewall' ), true );
			$p_manual = isset( $cfg['privacy'] ) ? $cfg['privacy'] : '';
			$p_url    = ! empty( $rep['privacy']['page'] ) && 0 === strpos( (string) $rep['privacy']['page'], 'http' ) ? $rep['privacy']['page'] : '';
			if ( 'static' === $type && ! empty( $rep['privacy']['page'] ) && ! $p_url ) {
				$p_url = 0 === strpos( $rep['privacy']['page'], '/' ) ? untrailingslashit( $site['url'] ) . $rep['privacy']['page'] : trailingslashit( $site['url'] ) . $rep['privacy']['page'];
			}
			$p_ok     = $p_url && self::page_exists( $p_url );
			$p_page   = 'nee' !== $p_manual && ( 'ja' === $p_manual || $p_ok );
			if ( $p_url ) {
				$out['internal'][] = $host . ': privacypagina ' . ( $p_ok ? 'gevonden op ' . $p_url : 'gemeld door de site (' . $p_url . '), maar die geeft geen pagina terug' ) . '. Klopt dat niet? Zet bij de site Privacypagina op ja of nee.';
			}
			$pend = $rep ? self::pending_updates( $rep ) : array(
				'blocked' => array(),
				'open'    => array(),
			);
			if ( $pend['open'] ) {
				$out['internal'][] = $host . ': updates nog niet geïnstalleerd: ' . implode( ', ', $pend['open'] ) . '.';
			}
			if ( $pend['blocked'] ) {
				$out['internal'][] = $host . ': updates geblokkeerd door de PHP-versie: ' . implode( ', ', $pend['blocked'] ) . '.';
			}
			$cfg['blocked'] = $pend['blocked'];
			$scan     = isset( $s['cookies'] ) ? $s['cookies'] : null;
			$p_cookie = $p_cookie || ( $scan && ! empty( $scan['banners'] ) );
			if ( $p_cookie ) {
				$named          = $scan ? array_merge( FTWS_Cookies::needs_consent( $scan, 'ja' ), FTWS_Cookies::needs_consent( $scan, 'mogelijk' ) ) : array();
				$site['good'][] = 'Er staat een cookiemelding op je site' . ( $named ? ', die bezoekers toestemming vraagt voor onder meer ' . self::list_nl( array_slice( $named, 0, 4 ) ) : '' ) . '.';
			}
			if ( $p_page ) {
				$site['good'][] = 'Je privacyverklaring staat online.';
			}
			if ( $dom && ! empty( $dom['mx'] ) && empty( array_filter( $dom['flags'], function ( $f ) { return 'mail' === $f['cat'] && 'info' !== $f['level']; } ) ) ) { // phpcs:ignore
				$site['good'][] = 'E-mail namens ' . $host . ' is beschermd tegen misbruik (SPF).';
			}
			$ren = self::hosting_renewal( $host );
			if ( $ren ) {
				$site['good'][] = 'Je abonnement ' . $ren['name'] . ' wordt verlengd op ' . wp_date( 'j F Y', $ren['date'] ) . '.';
			} elseif ( $dom && ! empty( $dom['wned']['auto_renew'] ) && empty( $dom['cancelled'] ) && ! empty( $dom['expires']['date'] ) && 'Extern' === ( isset( $cfg['hosting'] ) ? $cfg['hosting'] : '' ) ) {
				$site['good'][] = 'Je domeinnaam ' . $host . ' verlengt automatisch (volgende keer ' . wp_date( 'j F Y', $dom['expires']['date'] ) . ').';
			} elseif ( ( ! empty( $cfg['hosting'] ) ? $cfg['hosting'] : ( isset( $s['hosting'] ) ? $s['hosting'] : '' ) ) && ! in_array( ! empty( $cfg['hosting'] ) ? $cfg['hosting'] : $s['hosting'], array( 'Extern', 'Onbekend' ), true ) ) {
				$out['internal'][] = $host . ': geen verlengdatum ingevuld bij het hostingabonnement, dus geen verlengdatum in het rapport.';
			}
			if ( 'nieuw' === ( isset( $cfg['advies'] ) ? $cfg['advies'] : '' ) ) {
				$out['points'][] = self::point( $host . '|nieuw', 'kans', 'Mijn advies: een nieuwe website', 'Je website is gebouwd op een thema dat niet meer wordt onderhouden. Daardoor kan hij niet over op een nieuwere PHP-versie, en blijven er updates liggen. Het thema aanpassen zodat het weer werkt is veel uitzoekwerk, en bij de volgende PHP-versie of WordPress-update begint dat opnieuw. Dat kost steeds tijd en geld, zonder dat je er een betere website voor terugkrijgt.' . "\n\n" . 'Mijn advies is daarom om een nieuwe website te laten bouwen. Die is veilig, snel, goed te vinden in Google en prettig op de telefoon, en daarna kan alles weer gewoon bijgewerkt worden.', 'Wil je weten wat de mogelijkheden zijn? Beantwoord deze mail, dan neem ik contact met je op.' );
			}
			if ( $site['speed'] && null !== $site['speed']['mobile'] && $site['speed']['mobile'] >= 90 ) {
				$site['good'][] = 'Je site is snel: score ' . $site['speed']['mobile'] . ' van de 100 op mobiel.';
			}

			// Aandachtspunten in klanttaal.
			foreach ( self::site_points( $host, $type, $rep, $flags, $cfg, $dom, $up, $site['speed'], $scan, $p_cookie ) as $pt ) {
				$out['points'][] = $pt;
			}

			// Privacypagina gemeld door de site, maar niet bereikbaar.
			if ( $p_url && ! $p_ok && '' === $p_manual ) {
				$out['points'][] = self::point( $host . '|privacyp', 'orange', 'Privacyverklaring niet gevonden', 'Ik vond op ' . $host . ' geen werkende privacyverklaring. Die is verplicht zodra je persoonsgegevens verwerkt, bijvoorbeeld via een contactformulier.' );
			}

			// Werk uit het logboek.
			foreach ( isset( $notes[ FTWS_Util::site_id( $url ) ] ) ? $notes[ FTWS_Util::site_id( $url ) ] : array() as $n ) {
				if ( $n['time'] >= $from && $n['time'] < $to ) {
					$out['work'][]   = array(
						't'       => (int) $n['time'],
						'host'    => $host,
						'text'    => $n['text'],
						'minutes' => (int) $n['minutes'],
					);
					$out['minutes'] += (int) $n['minutes'];
				}
			}
			$out['sites'][] = $site;
		}

		// Domeinen zonder eigen website (doorverwijzingen, mail).
		foreach ( $m['domains'] as $d ) {
			if ( in_array( $d, $site_hosts, true ) ) {
				continue;
			}
			$it = isset( $dom_items[ $d ] ) ? $dom_items[ $d ] : null;
			if ( $it && ! empty( $it['cancelled'] ) ) {
				continue;
			}
			$redir = $it ? FTWS_Domains::redirect_target( $it ) : '';
			if ( $redir && in_array( $redir, $site_hosts, true ) ) {
				foreach ( $out['sites'] as $k => $s ) {
					if ( $s['host'] === $redir ) {
						$out['sites'][ $k ]['aliases'][] = $d;
					}
				}
			} else {
				$out['domains'][] = array(
					'domain'  => $d,
					'redir'   => $redir,
					'expires' => ! empty( $it['expires']['date'] ) ? (int) $it['expires']['date'] : 0,
					'auto'    => ! empty( $it['wned']['auto_renew'] ),
				);
			}
			if ( $it ) {
				foreach ( self::domain_points( $d, $it ) as $pt ) {
					$out['points'][] = $pt;
				}
			}
		}

		// Per klant.
		$hosting_paid = false;
		$contract     = false;
		$wordpress    = false;
		foreach ( $m['sites'] as $s ) {
			// Ingevulde hosting, anders wat het dashboard zelf herkent (zoals op de kaart).
			$h = ! empty( $s['cfg']['hosting'] ) ? $s['cfg']['hosting'] : ( isset( $s['hosting'] ) ? $s['hosting'] : '' );
			if ( $h && ! in_array( $h, array( 'Extern', 'Onbekend' ), true ) ) {
				$hosting_paid = true;
			}
			if ( isset( $s['cfg']['contract'] ) && 'ja' === $s['cfg']['contract'] ) {
				$contract = true;
			}
			if ( 'static' !== ( isset( $s['type'] ) ? $s['type'] : 'wordpress' ) ) {
				$wordpress = true;
			}
		}
		if ( $hosting_paid && 'ja' !== ( isset( $c['avg'] ) ? $c['avg'] : '' ) ) {
			$link            = ! empty( $c['avg_link'] ) ? $c['avg_link'] : '';
			$out['points'][] = self::point( 'avg', 'orange', 'Verwerkersovereenkomst', 'Omdat ik je website host, verwerk ik gegevens voor jou. De AVG vraagt daarvoor een verwerkersovereenkomst, en die is nog niet getekend.' . ( $link ? ' Met de knop hieronder lees je hem en geef je in een minuut akkoord.' : '' ), '', $link, 'Verwerkersovereenkomst bekijken en bevestigen' );
			if ( ! $link ) {
				$fd   = FTWS_Ftweb::data();
				$vok  = FTWS_Ftweb::vok_for( $c );
				$when = ! empty( $fd['fetched'] ) ? ' (laatst opgehaald ' . wp_date( 'j M H:i', $fd['fetched'] ) . ')' : '';
				if ( ! FTWS_Ftweb::active() ) {
					$why = 'de koppeling met ftweb.nl is niet ingesteld (Instellingen > Koppeling met ftweb.nl).';
				} elseif ( ! $vok ) {
					$why = 'op ftweb.nl staat geen uitnodiging met het e-mailadres (' . ( ! empty( $c['email'] ) ? $c['email'] : 'leeg' ) . ') of de naam (' . ( isset( $c['naam'] ) ? $c['naam'] : '' ) . ') van deze klant' . $when . '. Klopt het e-mailadres op de klantkaart met dat van de uitnodiging?';
				} elseif ( 'pending' !== $vok['status'] ) {
					$why = 'de uitnodiging op ftweb.nl heeft status "' . $vok['status'] . '"' . $when . '.';
				} elseif ( empty( $fd['versie'] ) || version_compare( $fd['versie'], '1.2.0', '<' ) ) {
					$why = 'de koppelplugin op ftweb.nl is ouder dan 1.2.0 en stuurt de link nog niet mee. Werk hem bij en klik op Gegevens verversen.';
				} else {
					$why = 'de uitnodiging is gevonden, maar zonder link. Kies in de instellingen van de verwerkersovereenkomst op ftweb.nl de akkoordpagina.';
				}
				$out['internal'][] = 'Geen knop voor de verwerkersovereenkomst: ' . $why;
			}
		} elseif ( ! $hosting_paid && 'ja' !== ( isset( $c['avg'] ) ? $c['avg'] : '' ) ) {
			$out['internal'][] = 'Geen punt over de verwerkersovereenkomst: de hosting van deze klant staat op Extern of is onbekend.';
		}
		$redesign = false;
		foreach ( $m['sites'] as $s ) {
			if ( isset( $s['cfg']['advies'] ) && 'nieuw' === $s['cfg']['advies'] ) {
				$redesign = true;
			}
		}
		if ( $hosting_paid && ! $contract && ! $redesign ) {
			$price           = self::content_price();
			$standaard       = $wordpress ? 'updates, dagelijkse back-ups en monitoring' : 'dagelijkse back-ups en monitoring';
			$out['points'][] = self::point( 'contract', 'kans', 'Ook je content laten bijwerken?', 'Ik host en onderhoud je website. De ' . $standaard . ' zijn dus standaard geregeld. Wil je ook dat de inhoud van je website actueel blijft? Met de Contentservice pak ik twee keer per jaar je website aan: een paar nieuwe projecten erbij, teksten vernieuwen, afbeeldingen vervangen of toevoegen, of een dienst anders beschrijven. Kleine wijzigingen, zoals andere openingstijden of een vakantiemelding, kun je me het hele jaar door mailen. Die pas ik dan meteen voor je aan.', 'Contentservice is mogelijk voor ' . FTWS_Ftweb::eur( $price ) . ' per maand (ex btw). Meteen regelen? Beantwoord deze mail, dan neem ik contact met je op.' );
		}
		usort(
			$out['work'],
			function ( $a, $b ) {
				return $a['t'] - $b['t'];
			}
		);
		$out['level'] = 'green';
		foreach ( $out['points'] as $pt ) {
			if ( 'red' === $pt['level'] ) {
				$out['level'] = 'red';
				break;
			}
			if ( 'orange' === $pt['level'] ) {
				$out['level'] = 'orange';
			}
		}
		return $out;
	}

	private static function point( $key, $level, $title, $text, $offer = '', $link = '', $link_label = '' ) {
		return compact( 'key', 'level', 'title', 'text', 'offer', 'link', 'link_label' );
	}

	/** Einde beveiligingsupdates per PHP-versie (php.net). */
	const PHP_EOL = array(
		'5.6' => '2018-12-31',
		'7.0' => '2019-01-10',
		'7.1' => '2019-12-01',
		'7.2' => '2020-11-30',
		'7.3' => '2021-12-06',
		'7.4' => '2022-11-28',
		'8.0' => '2023-11-26',
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
	);

	/** Volgende verlengdatum van het hostingabonnement van een domein (op basis van startdatum en periode). */
	private static function hosting_renewal( $host ) {
		$subs = FTWS_CRM::subs();
		foreach ( isset( $subs[ $host ] ) ? $subs[ $host ] : array() as $sub ) {
			if ( 'hosting' !== $sub['type'] ) {
				continue;
			}
			$today = new DateTime( 'today', wp_timezone() );
			if ( ! empty( $sub['renew'] ) ) {
				// Verlengdatum als dag-maand (bijv. 01-04): eerstvolgende keer vanaf vandaag.
				list( $dd, $mm ) = array_map( 'intval', explode( '-', $sub['renew'] ) );
				$d               = new DateTime( 'today', wp_timezone() );
				if ( 'maand' === $sub['periode'] ) {
					$d->setDate( (int) $d->format( 'Y' ), (int) $d->format( 'n' ), min( $dd, (int) $d->format( 't' ) ) );
					if ( $d < $today ) {
						$d->modify( 'first day of next month' );
						$d->setDate( (int) $d->format( 'Y' ), (int) $d->format( 'n' ), min( $dd, (int) $d->format( 't' ) ) );
					}
				} else {
					$d->setDate( (int) $d->format( 'Y' ), $mm, $dd );
					$step = 'kwartaal' === $sub['periode'] ? '+3 months' : '+1 year';
					if ( 'kwartaal' === $sub['periode'] ) {
						$d->modify( '-1 year' );
					}
					$guard = 0;
					while ( $d < $today && $guard++ < 10 ) {
						$d->modify( $step );
					}
				}
			} elseif ( ! empty( $sub['start'] ) ) {
				$d = DateTime::createFromFormat( '!Y-m-d', $sub['start'], wp_timezone() );
				if ( ! $d ) {
					continue;
				}
				$step  = 'jaar' === $sub['periode'] ? '+1 year' : ( 'kwartaal' === $sub['periode'] ? '+3 months' : '+1 month' );
				$guard = 0;
				while ( $d < $today && $guard++ < 600 ) {
					$d->modify( $step );
				}
			} else {
				continue;
			}
			return array(
				'name' => $sub['omschrijving'] ? $sub['omschrijving'] : 'webhosting',
				'date' => $d->getTimestamp(),
			);
		}
		return null;
	}

	/** Updates die klaarstaan: [blocked => [...naam...], open => [...naam...]] (blocked = vraagt een nieuwere PHP-versie). */
	private static function pending_updates( $rep ) {
		$out = array(
			'blocked' => array(),
			'open'    => array(),
		);
		$php = isset( $rep['php_version'] ) ? FTWS_Util::minor( $rep['php_version'] ) : '';
		foreach ( array( 'plugins', 'themes' ) as $key ) {
			foreach ( isset( $rep[ $key ] ) ? (array) $rep[ $key ] : array() as $p ) {
				if ( empty( $p['update'] ) ) {
					continue;
				}
				$label = $p['name'] . ' ' . $p['update'];
				if ( ! empty( $p['requires_php'] ) && $php && version_compare( $php, $p['requires_php'], '<' ) ) {
					$out['blocked'][] = $label . ' (vraagt PHP ' . $p['requires_php'] . ')';
				} else {
					$out['open'][] = $label;
				}
			}
		}
		if ( ! empty( $rep['core_update'] ) ) {
			$out['open'][] = 'WordPress ' . ( is_array( $rep['core_update'] ) && isset( $rep['core_update']['version'] ) ? $rep['core_update']['version'] : '' );
		}
		return $out;
	}

	/** Bestaat de gevonden privacypagina echt (200)? */
	private static function page_exists( $url ) {
		$r = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 3,
			)
		);
		return ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r );
	}

	private static function summarize_events( $events ) {
		$s = array(
			'plugins' => array(),
			'themes'  => array(),
			'core'    => '',
			'php'     => '',
			'ssl'     => false,
		);
		foreach ( $events as $e ) {
			if ( 'plugin' === $e['type'] ) {
				$s['plugins'][ $e['name'] ] = true;
			} elseif ( 'theme' === $e['type'] ) {
				$s['themes'][ $e['name'] ] = true;
			} elseif ( 'core' === $e['type'] ) {
				$s['core'] = $e['to'];
			} elseif ( 'php' === $e['type'] ) {
				$s['php'] = $e['to'];
			} elseif ( 'ssl' === $e['type'] ) {
				$s['ssl'] = true;
			}
		}
		$s['plugins'] = array_keys( $s['plugins'] );
		$s['themes']  = array_keys( $s['themes'] );
		return $s;
	}

	/** "a, b en c" */
	private static function list_nl( $items ) {
		$items = array_values( $items );
		if ( count( $items ) < 2 ) {
			return implode( '', $items );
		}
		$last = array_pop( $items );
		return implode( ', ', $items ) . ' en ' . $last;
	}

	private static function site_points( $host, $type, $rep, $flags, $cfg, $dom, $up, $speed, $scan = null, $banner = false ) {
		$out  = array();
		$seen = array();
		$cookies_ok = ! empty( $rep['privacy']['cookie'] ) || in_array( isset( $cfg['cookies'] ) ? $cfg['cookies'] : '', array( 'ja', 'cookiewall' ), true );
		$privacy_ok = 'ja' === ( isset( $cfg['privacy'] ) ? $cfg['privacy'] : '' );
		$contract   = 'ja' === ( isset( $cfg['contract'] ) ? $cfg['contract'] : '' );
		$all        = $flags;
		if ( $dom && ! empty( $dom['flags'] ) ) {
			foreach ( $dom['flags'] as $f ) {
				if ( in_array( $f['cat'], array( 'mail', 'domein' ), true ) ) {
					$all[] = $f;
				}
			}
		}
		foreach ( $all as $f ) {
			$k = $host . '|' . $f['cat'];
			$t = $f['text'];
			switch ( $f['cat'] ) {
				case 'ssl':
					if ( 'info' === $f['level'] || isset( $seen[ $k ] ) ) {
						break;
					}
					$why = false !== stripos( $t, 'hoort niet' ) ? 'Het beveiligingscertificaat past niet bij ' . $host . ', waardoor bezoekers een waarschuwing kunnen krijgen.'
						: ( false !== stripos( $t, 'verloopt' ) ? 'Het beveiligingscertificaat van ' . $host . ' verloopt binnenkort.' : 'De beveiligde verbinding (https) van ' . $host . ' werkt niet goed.' );
					$out[]      = self::point( $k, $f['level'], 'Beveiligde verbinding', $why, 'Ik zorg voor een geldig certificaat dat vanzelf vernieuwt.' );
					$seen[ $k ] = 1;
					break;
				case 'php':
					if ( isset( $seen[ $k ] ) ) {
						break;
					}
					$minor = FTWS_Util::minor( isset( $rep['php_version'] ) ? $rep['php_version'] : '' );
					$eol   = isset( self::PHP_EOL[ $minor ] ) ? strtotime( self::PHP_EOL[ $minor ] ) : 0;
					$txt   = $host . ' draait op PHP ' . $minor . ', de programmeertaal waarop WordPress werkt.';
					if ( $eol && $eol < time() ) {
						$txt .= ' Deze versie krijgt sinds ' . wp_date( 'F Y', $eol ) . ' geen beveiligingsupdates meer.';
					} elseif ( $eol ) {
						$txt .= ' Deze versie krijgt nog beveiligingsupdates tot ' . wp_date( 'j F Y', $eol ) . '.';
					}
					if ( ! empty( $cfg['blocked'] ) ) {
						$txt .= 1 === count( $cfg['blocked'] ) ? ' Daardoor kan een update van een onderdeel van je website niet worden geïnstalleerd.' : ' Daardoor kunnen ' . count( $cfg['blocked'] ) . ' updates van onderdelen van je website niet worden geïnstalleerd.';
					}
					if ( 'nieuw' === ( isset( $cfg['advies'] ) ? $cfg['advies'] : '' ) ) {
						$txt .= ' Zie ook mijn advies hieronder.';
					}
					$out[]      = self::point( $k, $f['level'], 'Verouderde PHP-versie', $txt );
					$seen[ $k ] = 1;
					break;
				case 'updates':
					break; // updates voert Frank zelf uit; staan alleen in de notities voor hem.
				case 'privacy':
					if ( preg_match( '/^Tracking/i', $t ) && ! $scan && ! $cookies_ok && ! isset( $seen[ $k . 'c' ] ) ) {
						$what            = ! empty( $rep['privacy']['tracking'] ) ? implode( ', ', (array) $rep['privacy']['tracking'] ) : 'statistieken of advertentiecookies';
						$out[]           = self::point( $k . 'c', 'orange', 'Cookiemelding ontbreekt', 'Op ' . $host . ' draait ' . $what . '. Volgens de AVG moet een bezoeker daar eerst toestemming voor geven, maar er staat geen cookiemelding op de site.', 'Ik plaats een cookiemelding die aan de regels voldoet.' );
						$seen[ $k . 'c' ] = 1;
					} elseif ( preg_match( '/privacypagina/i', $t ) && ! $privacy_ok && ! isset( $seen[ $k . 'p' ] ) ) {
						$out[]           = self::point( $k . 'p', 'orange', 'Privacyverklaring niet gevonden', 'Ik vond op ' . $host . ' geen privacyverklaring. Die is verplicht zodra je persoonsgegevens verwerkt, bijvoorbeeld via een contactformulier.', 'Ik help je aan een privacyverklaring en zet hem op de site.' );
						$seen[ $k . 'p' ] = 1;
					}
					break;
				case 'mail':
					if ( preg_match( '/SMTP/i', $t ) && ! isset( $seen[ $k . 's' ] ) ) {
						$out[]           = self::point( $k . 's', 'info', 'Mail van je contactformulier', 'Het formulier op ' . $host . ' verstuurt mail op de eenvoudigste manier. Die belandt vaker in de spam, waardoor je een aanvraag kunt missen.', 'Ik stel verzending via een betrouwbare mailserver in.' );
						$seen[ $k . 's' ] = 1;
					} elseif ( preg_match( '/SPF/i', $t ) && ! isset( $seen[ $k . 'f' ] ) ) {
						$out[]           = self::point( $k . 'f', $f['level'], 'E-mailbeveiliging', 'Voor ' . $host . ' is niet goed vastgelegd wie namens jouw domein mag mailen (SPF). Daardoor belandt je mail sneller in de spam, of kan iemand anders namens jou mailen.', 'Ik stel dit voor je in.' );
						$seen[ $k . 'f' ] = 1;
					} elseif ( preg_match( '/DMARC/i', $t ) && ! empty( $dom['mx'] ) && ! isset( $seen[ $k . 'd' ] ) ) {
						$out[]           = self::point( $k . 'd', 'info', 'Extra e-mailbeveiliging', 'Voor ' . $host . ' ontbreekt DMARC, een extra controle die voorkomt dat anderen mail versturen die van jou lijkt te komen.', 'Ik stel dit voor je in.' );
						$seen[ $k . 'd' ] = 1;
					}
					break;
				case 'domein':
					if ( 'info' !== $f['level'] && ! isset( $seen[ $k ] ) ) {
						$out[]      = self::point( $k, $f['level'], 'Domeinnaam', 'Je domeinnaam ' . $host . ' verloopt binnenkort.', 'Ik zorg dat hij op tijd verlengd wordt.' );
						$seen[ $k ] = 1;
					}
					break;
			}
		}
		// Cookies en diensten van derden (scan van homepage en contactpagina).
		if ( $scan && ! $banner ) {
			$groups = array();
			$need   = false;
			foreach ( FTWS_Cookies::describe( $scan )['services'] as $sv ) {
				if ( 'nee' === $sv['consent'] ) {
					continue;
				}
				$groups[ $sv['cat'] ][] = $sv['name'];
				$need                   = $need || 'ja' === $sv['consent'];
			}
			if ( $groups ) {
				$parts = array();
				foreach ( array( 'marketing', 'ingesloten inhoud', 'statistiek', 'functioneel' ) as $cat ) {
					if ( ! empty( $groups[ $cat ] ) ) {
						$parts[] = $cat . ': ' . self::list_nl( $groups[ $cat ] );
					}
				}
				$out[] = self::point(
					$host . '|cookies',
					$need ? 'orange' : 'info',
					'Cookiemelding ontbreekt',
					'Op ' . $host . ' vond ik diensten die cookies plaatsen of gegevens van bezoekers doorsturen (' . implode( '; ', $parts ) . '). ' . ( $need ? 'Volgens de AVG moet een bezoeker daar eerst toestemming voor geven, maar er staat geen cookiemelding op de site.' : 'Afhankelijk van de instellingen is daar toestemming voor nodig, en er staat geen cookiemelding op de site.' ),
					'Ik plaats een cookiemelding die aan de regels voldoet en zorg dat deze diensten pas laden na toestemming.'
				);
			}
		}
		if ( $scan && in_array( 'gfonts', isset( $scan['services'] ) ? $scan['services'] : array(), true ) ) {
			$out[] = self::point( $host . '|gfonts', 'info', 'Lettertypen van Google', 'De lettertypen op ' . $host . ' worden van de servers van Google geladen. Daarbij gaat het IP-adres van elke bezoeker naar Google, zonder dat die daar toestemming voor gaf.', 'Ik zet de lettertypen op je eigen server. Je site ziet er precies hetzelfde uit.' );
		}
		if ( $up['pct'] < 99.5 && $up['incidents'] ) {
			$out[] = self::point( $host . '|bereik', $up['pct'] < 98 ? 'red' : 'orange', 'Bereikbaarheid', $host . ' was deze maand ' . $up['incidents'] . ' keer niet bereikbaar, in totaal ' . self::fmt_minutes( $up['down_min'] ) . '.', 'Ik zoek uit waar het aan ligt en los het op.' );
		}
		if ( $speed && null !== $speed['mobile'] ) {
			if ( $speed['mobile'] < 50 ) {
				$out[] = self::point( $host . '|speed', 'orange', 'Snelheid op mobiel', $host . ' scoort ' . $speed['mobile'] . ' van de 100 op mobiel. Een trage site kost bezoekers en scoort lager in Google.', 'Ik kan je site sneller maken: lichtere afbeeldingen, caching en minder overbodige scripts.' );
			} elseif ( $speed['mobile'] < 90 ) {
				$out[] = self::point( $host . '|speed', 'info', 'Snelheid kan beter', $host . ' scoort ' . $speed['mobile'] . ' van de 100 op mobiel. Dat is redelijk, maar er is nog winst te halen.', 'Ik kijk graag waar de snelste winst zit.' );
			}
		}
		return $out;
	}

	private static function domain_points( $d, $it ) {
		$out = array();
		foreach ( isset( $it['flags'] ) ? $it['flags'] : array() as $f ) {
			if ( 'ssl' === $f['cat'] && 'info' !== $f['level'] && ! FTWS_Domains::redirect_target( $it ) ) {
				continue; // los domein zonder site: SSL alleen melden als het doorverwijst
			}
			if ( 'ssl' === $f['cat'] && 'info' !== $f['level'] ) {
				$out[ $d . '|ssl' ] = self::point( $d . '|ssl', 'orange', 'Beveiligde verbinding', 'Wie https://' . $d . ' opent, krijgt een certificaatwaarschuwing in plaats van je website.', 'Ik zorg voor een geldig certificaat zodat de doorverwijzing ook via https werkt.' );
			}
			if ( 'domein' === $f['cat'] && 'info' !== $f['level'] ) {
				$out[ $d . '|domein' ] = self::point( $d . '|domein', $f['level'], 'Domeinnaam', 'Je domeinnaam ' . $d . ' verloopt binnenkort.', 'Ik zorg dat hij op tijd verlengd wordt.' );
			}
		}
		return array_values( $out );
	}

	/* ------------------------------------------------------------------ */
	/* Concepten                                                           */
	/* ------------------------------------------------------------------ */

	public static function reports() {
		$r = get_option( self::OPT_REPORTS, array() );
		return is_array( $r ) ? $r : array();
	}

	private static function save_reports( $r ) {
		krsort( $r );
		update_option( self::OPT_REPORTS, array_slice( $r, 0, self::KEEP, true ), false );
	}

	/** Concepten maken of verversen. Verstuurde rapporten blijven staan; noot en verborgen punten blijven bewaard. */
	public static function generate( $period, $only = null ) {
		$all  = self::reports();
		$list = isset( $all[ $period ] ) ? $all[ $period ] : array();
		$n    = 0;
		foreach ( self::client_map() as $nr => $m ) {
			if ( null !== $only && (string) $only !== (string) $nr ) {
				continue;
			}
			if ( ! $m['sites'] ) {
				continue; // alleen klanten met een website
			}
			$old = isset( $list[ $nr ] ) ? $list[ $nr ] : array();
			if ( isset( $old['status'] ) && 'verzonden' === $old['status'] ) {
				continue;
			}
			$data        = self::build( $nr, $period );
			$skip        = 'nee' === ( isset( $m['client']['rapport'] ) ? $m['client']['rapport'] : '' ) || empty( $m['client']['email'] );
			$list[ $nr ] = array(
				'status' => isset( $old['status'] ) && 'overgeslagen' === $old['status'] ? 'overgeslagen' : ( $skip ? 'overgeslagen' : 'concept' ),
				'reason' => $skip ? ( empty( $m['client']['email'] ) ? 'geen e-mailadres' : 'klant wil geen rapport' ) : ( isset( $old['reason'] ) ? $old['reason'] : '' ),
				'data'   => $data,
				'note'   => isset( $old['note'] ) ? $old['note'] : '',
				'hide'   => isset( $old['hide'] ) ? $old['hide'] : array(),
				'to'     => isset( $old['to'] ) && $old['to'] ? $old['to'] : ( isset( $m['client']['email'] ) ? $m['client']['email'] : '' ),
				'made'   => time(),
			);
			$n++;
		}
		$all[ $period ] = $list;
		self::save_reports( $all );
		return $n;
	}

	/* ------------------------------------------------------------------ */
	/* Mail                                                                */
	/* ------------------------------------------------------------------ */

	public static function subject( $r ) {
		$d = $r['data'];
		return 'Websiterapport ' . $d['label'] . ( 1 === count( $d['sites'] ) ? ': ' . $d['sites'][0]['host'] : '' );
	}

	/** De mail als HTML (tabellen en inline stijlen, zodat hij in elk mailprogramma goed oogt). */
	public static function html( $r ) {
		$d    = $r['data'];
		$cfg  = self::cfg();
		$hide = isset( $r['hide'] ) ? (array) $r['hide'] : array();
		$e    = 'esc_html';
		$navy = '#1E2A5E';
		$mut  = '#6B7393';
		$col  = array(
			'green'  => '#35A85A',
			'orange' => '#EFA23A',
			'red'    => '#E5484D',
			'info'   => '#8A93AD',
			'kans'   => '#2F6BFF',
		);
		$lvl_txt = array(
			'green'  => 'Je website is gezond',
			'orange' => 'Gezond, met een paar aandachtspunten',
			'red'    => 'Er is actie nodig',
		);
		$points = array_values(
			array_filter(
				$d['points'],
				function ( $p ) use ( $hide ) {
					return ! in_array( $p['key'], $hide, true );
				}
			)
		);
		$level = 'green';
		foreach ( $points as $p ) {
			if ( 'red' === $p['level'] ) {
				$level = 'red';
				break;
			}
			if ( 'orange' === $p['level'] ) {
				$level = 'orange';
			}
		}
		$font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
		$h    = '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e( self::subject( $r ) ) . '</title></head>';
		$h   .= '<body style="margin:0;padding:0;background:#FFFFFF;' . $font . 'color:' . $navy . ';">';
		$h   .= '<div style="display:none;max-height:0;overflow:hidden;">' . $e( $lvl_txt[ $level ] . '. Wat er goed gaat, wat ik deed en waar nog winst zit.' ) . '</div>';
		$h   .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#FFFFFF;"><tr><td align="center" style="padding:24px 12px;">';
		$h   .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;">';

		// Kop.
		$logo = '<table role="presentation" cellpadding="0" cellspacing="0" style="display:inline-table;vertical-align:middle;margin-right:10px;"><tr><td style="width:9px;height:9px;background:#8BC34A;border-radius:2px;font-size:0;">&nbsp;</td><td style="width:2px;font-size:0;">&nbsp;</td><td style="width:9px;height:9px;background:#2F6BFF;border-radius:2px;font-size:0;">&nbsp;</td></tr><tr><td colspan="3" style="height:2px;font-size:0;line-height:2px;">&nbsp;</td></tr><tr><td style="width:9px;height:9px;background:#3FB8E0;border-radius:2px;font-size:0;">&nbsp;</td><td style="width:2px;font-size:0;">&nbsp;</td><td style="width:9px;height:9px;background:#2F6BFF;border-radius:2px;font-size:0;">&nbsp;</td></tr></table>';
		$h   .= '<tr><td style="padding:4px 4px 16px;font-size:15px;font-weight:700;">' . $logo . $e( $cfg['from_name'] ) . '</td></tr>';

		// Pastelkleuren per soort kaart: [achtergrond, lijn].
		$pal  = array(
			'neutraal' => array( '#EFF2F6', '#DDE2EA' ),
			'blauw'    => array( '#E6F0FF', '#C9DCFA' ),
			'goed'     => array( '#E9FEEF', '#BDEBCB' ),
			'opvallen' => array( '#E6F0FF', '#C9DCFA' ),
			'let_op'   => array( '#FFF8DC', '#F4DD98' ),
			'kritiek'  => array( '#FFEEEE', '#F6C4C4' ),
			'wit'      => array( '#FFFFFF', '#DDE2EA' ),
		);
		$by_level = array(
			'green'  => 'goed',
			'orange' => 'let_op',
			'red'    => 'kritiek',
		);
		$card = function ( $inner, $bg = '#FFFFFF', $border = '#DDE2EA', $bw = 1 ) {
			return '<tr><td style="background:' . $bg . ';border:' . (int) $bw . 'px solid ' . $border . ';border-radius:12px;padding:22px 24px;">' . $inner . '</td></tr><tr><td style="height:14px;font-size:0;line-height:14px;">&nbsp;</td></tr>';
		};

		// Persoonlijk bericht (instelling "Bericht bovenaan" en/of de notitie bij dit concept) in een wit kader
		// boven het rapport. Dan staat de aanhef daar; anders in het statuskader.
		$hello   = 'Hoi' . ( $d['client']['contact'] ? ' ' . $d['client']['contact'] : '' ) . ',';
		$hello_p = '<p style="margin:0 0 10px;font-size:15px;line-height:1.6;">' . $e( $hello ) . '</p>';
		$msg     = trim( (string) $cfg['message'] );
		$note    = ! empty( $r['note'] ) ? trim( (string) $r['note'] ) : '';
		if ( '' !== $msg || '' !== $note ) {
			$m = $hello_p;
			if ( '' !== $msg ) {
				$m .= '<p style="margin:0;font-size:15px;line-height:1.6;">' . nl2br( $e( $msg ) ) . '</p>';
			}
			if ( '' !== $note ) {
				$m .= '<p style="margin:' . ( '' !== $msg ? '14px' : '0' ) . ' 0 0;font-size:15px;line-height:1.6;">' . nl2br( $e( $note ) ) . '</p>';
			}
			$h      .= $card( $m, $pal['wit'][0], $pal['wit'][1] );
			$hello_p = '';
		}

		// Status + vaste openingstekst.
		$in  = '<div style="font-size:13px;color:' . $mut . ';text-transform:uppercase;letter-spacing:.04em;">Websiterapport ' . $e( $d['label'] ) . '</div>';
		$in .= '<div style="font-size:22px;font-weight:700;margin:6px 0 14px;"><span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:' . $col[ $level ] . ';margin-right:8px;vertical-align:middle;"></span>' . $e( $lvl_txt[ $level ] ) . '</div>';
		$in .= $hello_p;
		$in .= '<p style="margin:0;font-size:15px;line-height:1.6;">' . nl2br( $e( $cfg['intro'] ) ) . '</p>';
		$h  .= $card( $in, $pal[ $by_level[ $level ] ][0], $pal[ $by_level[ $level ] ][1] );

		// Per site.
		foreach ( $d['sites'] as $s ) {
			$x  = '<div style="font-size:18px;font-weight:700;margin:0 0 2px;"><a href="' . esc_url( $s['url'] ) . '" style="color:' . $navy . ';text-decoration:none;">' . $e( $s['host'] ) . '</a></div>';
			if ( $s['aliases'] ) {
				$x .= '<div style="font-size:13px;color:' . $mut . ';">Ook bereikbaar via ' . $e( implode( ', ', $s['aliases'] ) ) . '</div>';
			}
			// Kerncijfers.
			$tiles   = array();
			$tiles[] = array( self::pct( $s['uptime']['pct'] ), 'bereikbaar' );
			if ( $s['speed'] && null !== $s['speed']['mobile'] ) {
				$delta = '';
				if ( null !== $s['speed']['prev_mobile'] && $s['speed']['prev_mobile'] !== $s['speed']['mobile'] ) {
					$diff  = $s['speed']['mobile'] - $s['speed']['prev_mobile'];
					$delta = ' (' . ( $diff > 0 ? '+' : '' ) . $diff . ')';
				}
				$tiles[] = array( $s['speed']['mobile'] . '%' . $delta, 'snelheid mobiel' );
				if ( null !== $s['speed']['desktop'] ) {
					$tiles[] = array( $s['speed']['desktop'] . '%', 'snelheid desktop' );
				}
			}
			if ( $s['ssl'] && $s['ssl'] > time() ) {
				$tiles[] = array( "\u{1F512}", 'ssl actief' );
			}
			// Twee tegels per rij, zodat ze ook op een telefoon passen.
			$x .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:14px 0 4px;table-layout:fixed;"><colgroup><col><col width="8" style="width:8px;"><col></colgroup>';
			foreach ( array_chunk( $tiles, 2 ) as $r => $row ) {
				$x .= ( $r ? '<tr><td colspan="3" style="height:8px;font-size:0;line-height:0;">&nbsp;</td></tr>' : '' ) . '<tr>';
				foreach ( array( 0, 1 ) as $i ) {
					$x .= $i ? '<td width="8" style="width:8px;font-size:0;line-height:0;">&nbsp;</td>' : '';
					if ( isset( $row[ $i ] ) ) {
						$x .= '<td style="background:#FFFFFF;border-radius:8px;padding:10px 8px;text-align:center;"><div style="font-size:17px;font-weight:700;">' . $e( $row[ $i ][0] ) . '</div><div style="font-size:12px;color:' . $mut . ';">' . $e( $row[ $i ][1] ) . '</div></td>';
					} else {
						$x .= '<td style="font-size:0;">&nbsp;</td>';
					}
				}
				$x .= '</tr>';
			}
			$x .= '</table>';
			if ( $s['good'] ) {
				$x .= '<div style="font-size:14px;font-weight:700;margin:16px 0 6px;">Wat goed gaat</div>';
				foreach ( $s['good'] as $g ) {
					$x .= '<div style="font-size:14px;line-height:1.55;margin:0 0 5px;padding-left:22px;position:relative;"><span style="color:#35A85A;font-weight:700;display:inline-block;width:22px;margin-left:-22px;">&#10003;</span>' . $e( $g ) . '</div>';
				}
			}
			$ev   = $s['events'];
			$done = array();
			if ( $ev['core'] ) {
				$done[] = 'WordPress bijgewerkt naar versie ' . $ev['core'] . '.';
			}
			if ( $ev['plugins'] ) {
				$names  = array_slice( $ev['plugins'], 0, 6 );
				$more   = count( $ev['plugins'] ) - count( $names );
				$done[] = count( $ev['plugins'] ) . ' plugin' . ( count( $ev['plugins'] ) > 1 ? 's' : '' ) . ' bijgewerkt: ' . implode( ', ', $names ) . ( $more > 0 ? ' en ' . $more . ' meer' : '' ) . '.';
			}
			if ( $ev['themes'] ) {
				$done[] = 'Thema bijgewerkt: ' . implode( ', ', $ev['themes'] ) . '.';
			}
			if ( $ev['php'] ) {
				$done[] = 'De server is overgezet naar PHP ' . FTWS_Util::minor( $ev['php'] ) . '.';
			}
			if ( $ev['ssl'] ) {
				$done[] = 'Het beveiligingscertificaat is vernieuwd.';
			}
			if ( $done ) {
				$x .= '<div style="font-size:14px;font-weight:700;margin:16px 0 6px;">Bijgehouden deze maand</div>';
				foreach ( $done as $g ) {
					$x .= '<div style="font-size:14px;line-height:1.55;margin:0 0 5px;padding-left:22px;"><span style="color:#2F6BFF;font-weight:700;display:inline-block;width:22px;margin-left:-22px;">&#8635;</span>' . $e( $g ) . '</div>';
				}
			}
			$h .= $card( $x, $pal['neutraal'][0], $pal['neutraal'][1] );
		}

		// Werk uit het logboek.
		if ( $d['work'] ) {
			$x = '<div style="font-size:16px;font-weight:700;margin:0 0 10px;">Wat ik deze maand voor je deed</div>';
			foreach ( $d['work'] as $w ) {
				$x .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 8px;"><tr><td style="width:62px;font-size:13px;color:' . $mut . ';vertical-align:top;padding-top:2px;">' . $e( wp_date( 'j M', $w['t'] ) ) . '</td><td style="font-size:14px;line-height:1.55;vertical-align:top;">' . $e( $w['text'] ) . ( count( $d['sites'] ) > 1 ? ' <span style="color:' . $mut . ';">(' . $e( $w['host'] ) . ')</span>' : '' ) . '</td></tr></table>';
			}
			if ( $d['minutes'] ) {
				$x .= '<div style="font-size:13px;color:' . $mut . ';margin-top:6px;">Totaal deze maand: ' . $e( self::fmt_minutes( $d['minutes'] ) ) . '</div>';
			}
			$h .= $card( $x, $pal['blauw'][0], $pal['blauw'][1] );
		}

		// Aandachtspunten en kansen.
		$att  = array_filter( $points, function ( $p ) { return 'kans' !== $p['level']; } ); // phpcs:ignore
		$kans = array_filter( $points, function ( $p ) { return 'kans' === $p['level']; } ); // phpcs:ignore
		$button = function ( $p ) use ( $e ) {
			if ( empty( $p['link'] ) ) {
				return '';
			}
			return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:10px 0 2px;"><tr><td style="background:#2F6BFF;border-radius:8px;"><a href="' . esc_url( $p['link'] ) . '" style="display:inline-block;padding:10px 18px;font-size:14px;font-weight:700;color:#FFFFFF;text-decoration:none;">' . $e( $p['link_label'] ? $p['link_label'] : 'Bekijken' ) . '</a></td></tr></table>';
		};
		if ( $att ) {
			$x = '<div style="font-size:16px;font-weight:700;margin:0 0 4px;">Aandachtspunten</div><div style="font-size:13px;color:' . $mut . ';margin:0 0 12px;">Notities uit de maandelijkse controle van je website.</div>';
			foreach ( $att as $p ) {
				$x .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 12px;border-left:4px solid ' . $col[ $p['level'] ] . ';"><tr><td style="padding:2px 0 2px 12px;">';
				$x .= '<div style="font-size:15px;font-weight:700;">' . $e( $p['title'] ) . '</div>';
				$x .= '<div style="font-size:14px;line-height:1.55;margin:2px 0 0;">' . $e( $p['text'] ) . '</div>';
				$x .= $button( $p );
				$x .= '</td></tr></table>';
			}
			$worst = 'neutraal';
			foreach ( $att as $p ) {
				if ( 'red' === $p['level'] ) {
					$worst = 'kritiek';
					break;
				}
				if ( 'orange' === $p['level'] ) {
					$worst = 'let_op';
				}
			}
			$h .= $card( $x, $pal[ $worst ][0], $pal[ $worst ][1] );
		}
		foreach ( $kans as $p ) {
			$advies = '|nieuw' === substr( $p['key'], -6 );
			$x      = '<div style="font-size:' . ( $advies ? '18' : '16' ) . 'px;font-weight:700;margin:0 0 8px;color:' . ( $advies ? '#1F4FBF' : $navy ) . ';">' . $e( $p['title'] ) . '</div>';
			$x     .= '<div style="font-size:14px;line-height:1.6;margin:0 0 10px;">' . nl2br( $e( $p['text'] ) ) . '</div>';
			$x     .= '<div style="font-size:14px;line-height:1.6;font-weight:700;' . ( $advies ? 'color:#1F4FBF;' : '' ) . '">' . $e( $p['offer'] ) . '</div>';
			$x     .= $button( $p );
			$h     .= $advies ? $card( $x, $pal['opvallen'][0], $pal['opvallen'][1] ) : $card( $x, $pal['blauw'][0], $pal['blauw'][1] );
		}

		// Losse domeinen.
		if ( $d['domains'] ) {
			$x = '<div style="font-size:16px;font-weight:700;margin:0 0 8px;">Je andere domeinnamen</div>';
			foreach ( $d['domains'] as $dm ) {
				$bits = array();
				if ( $dm['redir'] ) {
					$bits[] = 'verwijst door naar ' . $dm['redir'];
				}
				if ( $dm['expires'] ) {
					$bits[] = ( $dm['auto'] ? 'verlengt automatisch op ' : 'verloopt op ' ) . wp_date( 'j F Y', $dm['expires'] );
				}
				$x .= '<div style="font-size:14px;line-height:1.55;margin:0 0 4px;"><strong>' . $e( $dm['domain'] ) . '</strong>' . ( $bits ? ' <span style="color:' . $mut . ';">' . $e( implode( ', ', $bits ) ) . '</span>' : '' ) . '</div>';
			}
			$h .= $card( $x, $pal['neutraal'][0], $pal['neutraal'][1] );
		}

		// Afsluiting.
		$x  = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . nl2br( $e( $cfg['outro'] ) ) . '</p>';
		$x .= '<p style="margin:0;font-size:15px;line-height:1.6;">Groet,<br>' . nl2br( $e( $cfg['signature'] ) ) . '</p>';
		$h .= $card( $x, $pal['wit'][0], $pal['wit'][1] );
		$h .= '<tr><td style="padding:4px 8px 24px;font-size:12px;line-height:1.5;color:' . $mut . ';text-align:center;">Je ontvangt dit rapport omdat ik je website beheer. Liever geen maandrapport meer? Laat het me even weten.</td></tr>';
		$h .= '</table></td></tr></table></body></html>';
		return $h;
	}

	/** Platte tekst als alternatief voor mailprogramma's zonder HTML. */
	private static function text( $html ) {
		$t = preg_replace( '/<(br|\/p|\/div|\/tr)[^>]*>/i', "\n", $html );
		$t = html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( "/\n{3,}/", "\n\n", preg_replace( '/[ \t]+/', ' ', $t ) ) );
	}

	/** Eén rapport versturen. $test: alleen naar de afzender zelf. */
	public static function send( $period, $nr, $test = false ) {
		$all = self::reports();
		if ( empty( $all[ $period ][ $nr ]['data'] ) ) {
			return 'Rapport niet gevonden.';
		}
		$r   = $all[ $period ][ $nr ];
		$cfg = self::cfg();
		$to  = $test ? array( $cfg['from_email'] ) : array_filter( array_map( 'trim', explode( ',', (string) $r['to'] ) ), 'is_email' );
		if ( ! $to ) {
			return 'Geen geldig e-mailadres.';
		}
		$html    = self::html( $r );
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . $cfg['from_name'] . ' <' . $cfg['from_email'] . '>',
		);
		if ( $cfg['reply_to'] ) {
			$headers[] = 'Reply-To: ' . $cfg['reply_to'];
		}
		if ( ! $test && $cfg['bcc'] ) {
			$headers[] = 'Bcc: ' . $cfg['from_email'];
		}
		$alt = self::text( $html );
		$set = function ( $m ) use ( $alt ) {
			$m->AltBody = $alt; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		};
		add_action( 'phpmailer_init', $set );
		$ok = wp_mail( $to, ( $test ? '[TEST] ' : '' ) . self::subject( $r ), $html, $headers );
		remove_action( 'phpmailer_init', $set );
		if ( ! $ok ) {
			return 'Versturen mislukt. Controleer de mailinstellingen (SMTP).';
		}
		if ( ! $test ) {
			$all[ $period ][ $nr ]['status']  = 'verzonden';
			$all[ $period ][ $nr ]['sent_at'] = time();
			$all[ $period ][ $nr ]['sent_to'] = implode( ', ', $to );
			self::save_reports( $all );
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Beheer: formulieren                                                 */
	/* ------------------------------------------------------------------ */

	public static function url( $args = array() ) {
		$args = array_merge( array( 'tab' => 'rapporten' ), $args );
		if ( FTWS_Front::$rendering || ( ! empty( $_POST['ftws_front'] ) && FTWS_Front::enabled() ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return add_query_arg( $args, FTWS_Front::url() );
		}
		return add_query_arg( array_merge( array( 'page' => FTWS_Admin::HUB_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function valid_period( $p ) {
		return preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', (string) $p ) ? $p : self::prev_period();
	}

	/** Afhandeling van alle report_*-acties (nonce en rechten zijn al gecontroleerd in FTWS_Admin::handle_post). */
	public static function handle_post( $action ) {
		$p    = self::valid_period( isset( $_POST['p'] ) ? sanitize_text_field( wp_unslash( $_POST['p'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$nr   = isset( $_POST['k'] ) ? sanitize_text_field( wp_unslash( $_POST['k'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$args = array( 'p' => $p );
		$msg  = '';
		$all  = self::reports();
		switch ( $action ) {
			case 'report_cfg':
				self::save_cfg();
				$msg = 'Instellingen opgeslagen.';
				break;
			case 'report_psi':
				$n   = FTWS_PageSpeed::queue_all();
				$msg = $n ? 'Snelheid wordt gemeten voor ' . $n . ' site(s). Dat duurt een paar minuten; maak daarna de concepten opnieuw.' : 'Vul eerst een PageSpeed-sleutel in.';
				break;
			case 'report_generate':
				// Verse gegevens: ftweb.nl (verwerkersovereenkomst, domeinen) en bij één klant ook diens websites opnieuw controleren.
				FTWS_Ftweb::fetch();
				if ( '' !== $nr ) {
					$map   = self::client_map();
					$batch = array();
					foreach ( isset( $map[ $nr ]['sites'] ) ? array_keys( $map[ $nr ]['sites'] ) : array() as $url ) {
						FTWS_Hub::refresh( $url );
						$base                                 = FTWS_Static::base_url( $url );
						$batch[ FTWS_Util::site_id( $base ) ] = trailingslashit( $base );
					}
					// Snelheid van deze klant meteen opnieuw meten, niet via de wachtrij.
					FTWS_PageSpeed::measure( $batch );
				}
				$n   = self::generate( $p, '' !== $nr ? $nr : null );
				$msg = $n . ' concept(en) gemaakt voor ' . self::period_label( $p ) . '.';
				if ( '' !== $nr ) {
					$args['k'] = $nr;
				}
				break;
			case 'report_save':
			case 'report_test':
			case 'report_send':
				if ( empty( $all[ $p ][ $nr ] ) ) {
					$msg = 'Rapport niet gevonden.';
					break;
				}
				$args['k']                = $nr;
				$all[ $p ][ $nr ]['note'] = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				$all[ $p ][ $nr ]['to']   = FTWS_CRM::clean_emails( isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
				$show                     = isset( $_POST['show'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['show'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
				$hide                     = array();
				foreach ( $all[ $p ][ $nr ]['data']['points'] as $pt ) {
					if ( ! in_array( $pt['key'], $show, true ) ) {
						$hide[] = $pt['key'];
					}
				}
				$all[ $p ][ $nr ]['hide'] = $hide;
				if ( 'overgeslagen' === $all[ $p ][ $nr ]['status'] && 'report_send' !== $action ) {
					$all[ $p ][ $nr ]['status'] = 'overgeslagen';
				}
				self::save_reports( $all );
				if ( 'report_test' === $action ) {
					$err = self::send( $p, $nr, true );
					$msg = $err ? $err : 'Testmail verstuurd naar ' . self::cfg()['from_email'] . '.';
				} elseif ( 'report_send' === $action ) {
					$err = self::send( $p, $nr );
					$msg = $err ? $err : 'Rapport verstuurd.';
					if ( ! $err ) {
						unset( $args['k'] );
					}
				} else {
					$msg = 'Opgeslagen.';
				}
				break;
			case 'report_skip':
			case 'report_unskip':
				if ( ! empty( $all[ $p ][ $nr ] ) ) {
					$all[ $p ][ $nr ]['status'] = 'report_skip' === $action ? 'overgeslagen' : 'concept';
					$all[ $p ][ $nr ]['reason'] = 'report_skip' === $action ? 'handmatig overgeslagen' : '';
					self::save_reports( $all );
				}
				break;
			case 'report_send_all':
				$ok   = 0;
				$errs = array();
				foreach ( isset( $all[ $p ] ) ? $all[ $p ] : array() as $k => $r ) {
					if ( 'concept' === $r['status'] ) {
						$err = self::send( $p, $k );
						if ( $err ) {
							$errs[] = $k . ': ' . $err;
						} else {
							$ok++;
						}
					}
				}
				$msg = $ok . ' rapport(en) verstuurd.' . ( $errs ? ' Niet gelukt: ' . implode( '; ', $errs ) : '' );
				break;
		}
		if ( $msg ) {
			set_transient( 'ftws_rmsg_' . get_current_user_id(), $msg, 120 );
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Beheer: weergave                                                    */
	/* ------------------------------------------------------------------ */

	private static function form_open( $action, $extra = array(), $confirm = '' ) {
		$h  = '<form method="post" class="ftws-inline"' . ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . '>';
		$h .= wp_nonce_field( 'ftws', '_wpnonce', true, false );
		$h .= '<input type="hidden" name="ftws_action" value="' . esc_attr( $action ) . '">';
		if ( FTWS_Front::$rendering ) {
			$h .= '<input type="hidden" name="ftws_front" value="1">';
		}
		foreach ( $extra as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $h;
	}

	private static function button( $action, $label, $extra = array(), $class = 'button', $confirm = '' ) {
		return self::form_open( $action, $extra, $confirm ) . '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	public static function render_tab() {
		$p   = self::valid_period( isset( $_GET['p'] ) ? sanitize_text_field( wp_unslash( $_GET['p'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$nr  = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msg = get_transient( 'ftws_rmsg_' . get_current_user_id() );
		if ( $msg ) {
			delete_transient( 'ftws_rmsg_' . get_current_user_id() );
			echo '<div class="notice notice-info inline ftws-rnotice"><p>' . esc_html( $msg ) . '</p></div>';
		}
		$all = self::reports();
		if ( '' !== $nr && ! empty( $all[ $p ][ $nr ] ) ) {
			self::render_detail( $p, $nr, $all[ $p ][ $nr ] );
			return;
		}
		$list = isset( $all[ $p ] ) ? $all[ $p ] : array();

		// Periodekeuze.
		$opts = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$d                          = new DateTime( 'first day of this month', wp_timezone() );
			$d->modify( '-' . $i . ' month' );
			$opts[ $d->format( 'Y-m' ) ] = self::period_label( $d->format( 'Y-m' ) ) . ( 0 === $i ? ' (lopend)' : '' );
		}
		foreach ( array_keys( $all ) as $k ) {
			if ( ! isset( $opts[ $k ] ) ) {
				$opts[ $k ] = self::period_label( $k );
			}
		}
		echo '<div class="ftws-rhead"><form method="get" class="ftws-inline" action="' . esc_url( FTWS_Front::$rendering ? FTWS_Front::url() : admin_url( 'admin.php' ) ) . '">';
		if ( ! FTWS_Front::$rendering ) {
			echo '<input type="hidden" name="page" value="' . esc_attr( FTWS_Admin::HUB_SLUG ) . '">';
		}
		echo '<input type="hidden" name="tab" value="rapporten"><label><strong>Maand </strong><select name="p" onchange="this.form.submit()">';
		foreach ( $opts as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $k, $p, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></form> ';
		echo self::button( 'report_generate', $list ? 'Concepten verversen' : 'Concepten maken', array( 'p' => $p ), 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput
		$concepts = count( array_filter( $list, function ( $r ) { return 'concept' === $r['status']; } ) ); // phpcs:ignore
		if ( $concepts ) {
			echo ' ' . self::button( 'report_send_all', 'Alle ' . $concepts . ' concepten versturen', array( 'p' => $p ), 'button', 'Alle ' . $concepts . ' rapporten nu versturen naar de klanten?' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div>';
		echo '<p class="ftws-muted">Op de 1e van elke maand meet het dashboard de snelheid en maakt het om ongeveer 7:30 de concepten voor de vorige maand. Je krijgt dan een melding. Niets gaat de deur uit voordat jij op versturen klikt.</p>';

		if ( ! $list ) {
			echo '<div class="ftws-box"><p>Nog geen rapporten voor ' . esc_html( self::period_label( $p ) ) . '. Klik op <strong>Concepten maken</strong>.</p></div>';
		} else {
			$lvl = array(
				'green'  => 'gezond',
				'orange' => 'aandachtspunten',
				'red'    => 'actie nodig',
			);
			echo '<table class="widefat striped ftws-rtable"><thead><tr><th>Klant</th><th>Websites</th><th>Rapport</th><th>Aan</th><th>Status</th><th></th></tr></thead><tbody>';
			foreach ( $list as $k => $r ) {
				$d     = $r['data'];
				$hosts = implode( ', ', wp_list_pluck( $d['sites'], 'host' ) );
				$npts  = count( array_filter( $d['points'], function ( $pt ) use ( $r ) { return ! in_array( $pt['key'], (array) $r['hide'], true ); } ) ); // phpcs:ignore
				$st    = 'verzonden' === $r['status'] ? 'Verzonden ' . wp_date( 'j M H:i', $r['sent_at'] ) : ( 'overgeslagen' === $r['status'] ? 'Overgeslagen' . ( $r['reason'] ? ' (' . $r['reason'] . ')' : '' ) : 'Concept' );
				echo '<tr><td><strong>' . esc_html( $d['client']['naam'] ) . '</strong> <span class="ftws-muted">#' . esc_html( $k ) . '</span></td>';
				echo '<td>' . esc_html( $hosts ) . '</td>';
				echo '<td><span class="ftws-rdot ftws-rdot-' . esc_attr( $d['level'] ) . '"></span>' . esc_html( $lvl[ $d['level'] ] ) . ' · ' . (int) $npts . ' punt(en)' . ( $d['minutes'] ? ' · ' . esc_html( self::fmt_minutes( $d['minutes'] ) ) : '' ) . ( ! empty( $d['internal'] ) ? ' · <strong>' . count( $d['internal'] ) . ' notitie(s) voor jou</strong>' : '' ) . '</td>';
				echo '<td>' . esc_html( $r['to'] ? $r['to'] : '-' ) . '</td>';
				echo '<td>' . esc_html( $st ) . '</td>';
				echo '<td class="ftws-ractions"><a class="button" href="' . esc_url( self::url( array( 'p' => $p, 'k' => $k ) ) ) . '">' . ( 'verzonden' === $r['status'] ? 'Bekijken' : 'Nakijken' ) . '</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		self::render_settings( $p );
	}

	private static function render_detail( $p, $nr, $r ) {
		$d    = $r['data'];
		$sent = 'verzonden' === $r['status'];
		echo '<p><a href="' . esc_url( self::url( array( 'p' => $p ) ) ) . '">&larr; Alle rapporten ' . esc_html( self::period_label( $p ) ) . '</a></p>';
		echo '<h2 class="ftws-rtitle">' . esc_html( $d['client']['naam'] ) . ' <span class="ftws-muted">#' . esc_html( $nr ) . ' · ' . esc_html( self::subject( $r ) ) . '</span></h2>';
		if ( $sent ) {
			echo '<div class="notice notice-success inline"><p>Verstuurd op ' . esc_html( wp_date( 'j F Y H:i', $r['sent_at'] ) ) . ' naar ' . esc_html( isset( $r['sent_to'] ) ? $r['sent_to'] : $r['to'] ) . '.</p></div>';
		}
		if ( ! empty( $d['internal'] ) ) {
			echo '<div class="ftws-box ftws-rinternal"><strong>Alleen voor jou</strong> <span class="ftws-muted">(staat niet in de mail)</span><ul>';
			foreach ( $d['internal'] as $n ) {
				echo '<li>' . esc_html( $n ) . '</li>';
			}
			echo '</ul></div>';
		}
		echo '<div class="ftws-rgrid"><div class="ftws-rpreview"><iframe title="Voorbeeld van de mail" srcdoc="' . esc_attr( self::html( $r ) ) . '"></iframe></div><div class="ftws-rside">';
		if ( ! $sent ) {
			echo self::form_open( 'report_save', array( 'p' => $p, 'k' => $nr ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<p><label><strong>Aan</strong><br><input type="text" name="to" class="large-text" value="' . esc_attr( $r['to'] ) . '"></label><span class="ftws-muted">Meerdere adressen scheiden met een komma.</span></p>';
			echo '<p><label><strong>Persoonlijke noot</strong> <span class="ftws-muted">(optioneel, komt bovenaan)</span><br><textarea name="note" rows="4" class="large-text">' . esc_textarea( $r['note'] ) . '</textarea></label></p>';
			if ( $d['points'] ) {
				echo '<p><strong>Punten in het rapport</strong><br><span class="ftws-muted">Vinkje weg = niet tonen aan de klant.</span></p><div class="ftws-rpoints">';
				foreach ( $d['points'] as $pt ) {
					$on = ! in_array( $pt['key'], (array) $r['hide'], true );
					echo '<label class="ftws-rpoint"><input type="checkbox" name="show[]" value="' . esc_attr( $pt['key'] ) . '"' . checked( $on, true, false ) . '> <span class="ftws-rdot ftws-rdot-' . esc_attr( $pt['level'] ) . '"></span><span><strong>' . esc_html( $pt['title'] ) . '</strong><br><span class="ftws-muted">' . esc_html( $pt['text'] ) . '</span></span></label>';
				}
				echo '</div>';
			}
			echo '<p class="ftws-rbtns"><button class="button" name="ftws_action" value="report_save">Opslaan en voorbeeld verversen</button> ';
			echo '<button class="button" name="ftws_action" value="report_test">Testmail naar mij</button> ';
			echo '<button class="button button-primary" name="ftws_action" value="report_send" onclick="return confirm(\'Dit rapport nu versturen?\')">Versturen</button></p></form>';
			echo '<p>' . self::button( 'report_generate', 'Gegevens verversen', array( 'p' => $p, 'k' => $nr ) ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput
			echo 'overgeslagen' === $r['status'] ? self::button( 'report_unskip', 'Toch versturen', array( 'p' => $p, 'k' => $nr ) ) : self::button( 'report_skip', 'Deze maand overslaan', array( 'p' => $p, 'k' => $nr ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo '</p><p class="ftws-muted">De gegevens zijn een momentopname van ' . esc_html( wp_date( 'j M H:i', $r['made'] ) ) . '. "Gegevens verversen" controleert de websites van deze klant opnieuw en haalt de verwerkersovereenkomst opnieuw op bij ftweb.nl. Je noot en vinkjes blijven bewaard.</p>';
		}
		echo '</div></div>';
	}

	private static function render_settings( $p ) {
		$c    = self::cfg();
		$smtp = defined( 'FTWS_SMTP_HOST' ) && FTWS_SMTP_HOST;
		echo '<details class="ftws-box ftws-rsettings"><summary><strong>Instellingen maandrapport</strong></summary>';
		echo self::form_open( 'report_cfg', array( 'p' => $p ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th>Afzender</th><td><input type="text" name="from_name" value="' . esc_attr( $c['from_name'] ) . '" class="regular-text"> <input type="email" name="from_email" value="' . esc_attr( $c['from_email'] ) . '" class="regular-text"><p class="description">Gebruik hetzelfde adres als je SMTP-mailbox, anders belandt de mail sneller in de spam.</p></td></tr>';
		echo '<tr><th>Antwoorden naar</th><td><input type="email" name="reply_to" value="' . esc_attr( $c['reply_to'] ) . '" class="regular-text" placeholder="leeg = afzender"></td></tr>';
		echo '<tr><th>Kopie</th><td><label><input type="checkbox" name="bcc" value="1"' . checked( '1', $c['bcc'], false ) . '> Stuur mij een onzichtbare kopie (bcc) van elk rapport</label></td></tr>';
		echo '<tr><th>Bericht bovenaan</th><td><textarea name="message" rows="6" class="large-text">' . esc_textarea( $c['message'] ) . '</textarea><p class="description">Optioneel. Komt in een wit kader boven het rapport, met de aanhef erboven. Bijvoorbeeld een nieuwtje of het onderwerp dat je deze maand uitlicht. Laat leeg als je niets extra\'s te melden hebt.</p></td></tr>';
		echo '<tr><th>Openingstekst</th><td><textarea name="intro" rows="4" class="large-text">' . esc_textarea( $c['intro'] ) . '</textarea><p class="description">Vaste tekst voor elke maand, in het kader met de titel van het rapport.</p></td></tr>';
		echo '<tr><th>Afsluiting</th><td><textarea name="outro" rows="2" class="large-text">' . esc_textarea( $c['outro'] ) . '</textarea></td></tr>';
		echo '<tr><th>Ondertekening</th><td><textarea name="signature" rows="2" class="large-text">' . esc_textarea( $c['signature'] ) . '</textarea></td></tr>';
		echo '<tr><th>PageSpeed-sleutel</th><td>';
		if ( defined( 'FTWS_PSI_KEY' ) && FTWS_PSI_KEY ) {
			echo '<p>Ingesteld in wp-config.php.</p>';
		} else {
			echo '<input type="password" name="psi_key" value="' . esc_attr( get_option( FTWS_PageSpeed::OPT_KEY, '' ) ) . '" class="regular-text code" autocomplete="off">';
		}
		echo '<p class="description">Gratis aan te maken in Google Cloud: zet de "PageSpeed Insights API" aan en maak een API-sleutel. ' . esc_html( FTWS_PageSpeed::status_text() ) . '</p></td></tr>';
		echo '<tr><th>Mailserver</th><td>' . ( $smtp ? 'SMTP via wp-config.php: ' . esc_html( FTWS_SMTP_HOST ) . '.' : 'Nog geen SMTP ingesteld: WordPress verstuurt via de server zelf (of via je SMTP-plugin).' ) . '<p class="description">Zet in wp-config.php: <code>FTWS_SMTP_HOST</code>, <code>FTWS_SMTP_PORT</code> (587), <code>FTWS_SMTP_SECURE</code> (tls), <code>FTWS_SMTP_USER</code> en <code>FTWS_SMTP_PASS</code>. Het wachtwoord staat dan niet in de database.</p></td></tr>';
		echo '</table><p><button class="button button-primary">Opslaan</button></p></form>';
		echo '<p>' . self::button( 'report_psi', 'Snelheid nu meten', array( 'p' => $p ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</details>';
	}
}
