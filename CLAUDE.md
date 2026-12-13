# FTWeb Site Status, notities voor Claude

WordPress-plugin van Frank (FT Webdiensten, ftweb.nl). Eén plugin, twee rollen:
agent op elke klantsite (~30-40 sites) en hub op dashboard.ftweb.nl.

## Structuur
- `ftweb-site-status.php`: bootstrap, constanten, GitHub-updater (PUC v6 in `lib/`).
- `includes/class-ftws-agent.php`: rapport per site, REST `ftweb-status/v1/report` (header `X-FTWeb-Key`).
- `includes/class-ftws-hub.php`: ophalen (parallel, batches van 10), beoordelen, REST `ftweb-status/v1/hub` (param `key`, platte tekst of `format=json`).
- `includes/class-ftws-domains.php`: DNS/MX/SPF/DMARC/SSL/RDAP per domein.
- `includes/class-ftws-admin.php`: instellingen, hub-dashboard (tabs Overzicht, Klanten, Instellingen), cron (06:00 sites, 06:20 domeinen).
- Overzicht (sinds 1.2.0, kaarten sinds 1.3.0): één kaart per domein (thema lavendel/blauw, crème = klant/geld, zalm = abonnementen/waarschuwing); websites met site-gegevens, doorverwijzingen ingeklapt onder de site (+N), daarna Niet gekoppeld / Alleen mail / Geparkeerd. Opgebouwd in JS (`buildOverviewRows`) uit sites + domeinen; opslag ongewijzigd.
- `includes/class-ftws-static.php`: statusbestand `ftweb-status.php` voor statische sites (genereren, uitlezen, bestandsmanifest vergelijken). `FILE_VERSION` alleen ophogen als de inhoud van het statusbestand verandert (anders krijgt Frank onterecht 'download een nieuw exemplaar'). Hub-regel met URL die eindigt op een `.php`-bestand (naam vrij, niet /wp-…) = statische site.
- `includes/class-ftws-uptime.php`: bereikbaarheid elke 15 min, melding na 2 mislukte checks en bij herstel.
- `includes/class-ftws-alerts.php`: meldingen per mail en optioneel ntfy-push.
- `includes/class-ftws-ftweb.php`: koppeling met ftweb.nl (zie Afspraken).
- `includes/class-ftws-front.php` (1.5.0): dashboard op de voorkant op een geheim adres (`ftweb_status_front`: on, slug). Uitgelogd op het geheime adres: cookie `ftws_gate` (1 uur) en door naar wp-login.php; wp-login.php zonder die cookie geeft 404 (rp/resetpass/confirmaction/logout/postpass mogen wel). Werkt met 2FA-plugins die wp-login.php gebruiken. Noodknop: `define( 'FTWS_FRONT_OFF', true );`. Formulieren op de voorkant sturen `ftws_front=1` mee en komen terug op de voorkant. Instellingen blijven in wp-admin.
- Statische sites (1.5.0): de hub leest ook de homepage (`FTWS_Static::scan_home`) voor privacylink, cookiebanner en tracking.
- `includes/class-ftws-history.php` (1.6.0): gebeurtenissen per site (`ftweb_status_events`, per site_id): plugin/thema/WordPress-updates, PHP-wissel, nieuw SSL-certificaat. Vastgelegd aan het eind van `FTWS_Hub::refresh` door oude en nieuwe check te vergelijken. 400 dagen bewaard.
- `includes/class-ftws-pagespeed.php` (1.6.0): Google PageSpeed Insights (sleutel `ftweb_status_psi_key` of constante `FTWS_PSI_KEY`), mobiel + desktop, wachtrij `ftweb_status_psi_queue` verwerkt via single cron-events (2 sites per ronde). Resultaten in `ftweb_status_psi` (laatste 14 per site).
- `includes/class-ftws-report.php` (1.6.0): maandrapport per klant (klanten met minstens één website; klantveld `rapport` = 'nee' slaat over, geen e-mail ook). Dagelijkse cron 05:30: op de 1e PageSpeed in de wachtrij en 2 uur later concepten voor de vorige maand + melding aan Frank. Concepten in `ftweb_status_reports` [periode][klantnr] met momentopname `data`, `note`, `hide` (verborgen punt-keys), `to`, status concept/overgeslagen/verzonden. Aandachtspunten in klanttaal met aanbod (site_points/domain_points); interne signalen (beveiliging, admins, licenties, techniek, updates) komen nooit in het rapport; updates en twijfelgevallen staan in `data['internal']` ("Alleen voor jou" bij nakijken). Punten zijn feitelijke notities zonder aanbod (Frank wil geen verkooptekst onder elk punt); alleen de kaarten 'kans' (Contentservice: alleen als Frank host en site-veld `contract` niet 'ja'; prijs = ftweb-prijs met 'content' in de naam, nieuwe website bij site-veld `advies` = 'nieuw') hebben een uitnodigende zin. Kleuren: aandachtspunten pastelgroen, kanskaarten pastelblauw. Verlengdatum: hostingabonnement (type hosting, veld `renew` = 'DD-MM', ingevuld door Frank; oude `start` alleen als terugval) i.p.v. domeinnaam. PHP-einde beveiligingsupdates in `PHP_EOL`. Verwerkersovereenkomst: knop met `avg_link` (koppelplugin 1.2.0 geeft de link bij openstaande uitnodiging). Tabblad Rapporten (ook op de voorkant). Acties `report_*` lopen via `FTWS_Admin::handle_post`. SMTP via constantes `FTWS_SMTP_HOST/PORT/SECURE/USER/PASS` (phpmailer_init), wachtwoord dus niet in de database.
- `includes/class-ftws-cookies.php` (1.6.0): scan van homepage + contactpagina per site (in `FTWS_Hub::refresh` via `scan_cookies`, opgeslagen als `$site['cookies']`: services, own (Set-Cookie-namen), banners, pages). Catalogus SERVICES met naam, soort, toestemming (ja/mogelijk/nee), typische cookies en regex. JS-cookies kunnen niet gemeten worden: per dienst genoemd. Signaal oranje bij 'ja'-diensten zonder cookiemelding (vervangt de oude Tracking-hint), info bij alleen 'mogelijk' en bij Google Fonts. Google Analytics = 'mogelijk' (AP: privacyvriendelijk ingesteld mag zonder toestemming).
- `includes/class-ftws-crm.php`: logboek per site (AJAX), klantkaarten per klantnummer (incl. verwerkersovereenkomst `avg`) en abonnementen per domein (`ftweb_status_subs`: type hosting/onderhoud/domein/overig, omschrijving, bedrag excl. btw, periode maand/kwartaal/jaar, start). Bewerkt in het site- en domeinformulier; tabblad Abonnementen toont totalen.
- `includes/class-ftws-editor.php`: AJAX-opslag voor de formulieren (site + klant in één formulier, klant, domein). Na opslaan site: `FTWS_Hub::refresh( $url )` controleert alleen die site.
- `assets/hub.js`: dashboard met filters, sorteren, CSV, logboek, gezondheidsbalk (100 − 30/rood − 10/oranje − 2/info) met pop-up; alle tekst via textContent.
- XML-RPC-signaal: alleen als WordPress het niet uitzet én xmlrpc.php van buitenaf 405 'POST requests only' geeft (hub test dat zelf).

## Invoer
Formulieren in het dashboard (primair). Tekstinvoer onder Instellingen > Geavanceerd:
`url | sleutel | hosting | klant | klantnummer | contract | cookies | privacypagina` (oud formaat zonder klantnummer wordt herkend).
Klanten: `klantnummer | naam | contactpersoon | e-mail | telefoon | notitie | verwerkersovereenkomst`.
Cookies: ja/nee/cookiewall. Agent herkent cookiebanner-, trackingplugins en privacypagina (hints).

## Dagelijks rapport
Geplande taak "FTWeb dagelijks onderhoudsrapport" (07:55 Europe/Amsterdam) leest `https://dashboard.ftweb.nl/wp-json/ftweb-status/v1/hub?key=…` via WebFetch. Op de hub staat mu-plugin `ftweb-verberg-site.php` (noindex, voorkant 403, robots.txt met Allow voor /wp-json/ftweb-status/). Gebruik het /wp-json/-pad, niet ?rest_route= (robots-matching).

## Afspraken
- Frank wil geen tussentijdse releases: ideeën bundelen, versie ophogen, pas releasen als hij dat zegt.
- Bewust NIET: updates uitvoeren vanuit de hub, wachtwoorden opslaan. Automatisch inloggen is geparkeerd.
- Verzamellijst voor de volgende versie:
  - WNed /prices heeft velden tld, register, renew, transfer, min_years, reseller. Onduidelijk wat `reseller` is (Frank vraagt het na bij WNed). Voorlopig beide tonen: verlengprijs (renew) en reseller-waarde, in koppelplugin (ftweb repo) en in de details per domein.
  - Voorkant-dashboard (class-ftws-front.php) roept wp_head niet aan, dus het site-icoon van WordPress verschijnt daar niet. `wp_site_icon()` of een eigen favicon (logo met 4 blokjes, assets) in de <head> zetten.
- Domeinen (1.6.6): domeinveld `soort` = 'registratie' of automatisch herkende standaardpagina (`PARKED_PATTERNS`) = soort 'Domeinregistratie' (label 'Geen hosting'), zonder web/SSL-signalen. Domeincheck probeert http als https faalt (`via_http`, `https_error`) en herkent meta refresh / location in de HTML (`http_result`).
- Registry-gegevens (1.6.8): `FTWS_Domains::expiry` vraagt RDAP via rdap.org (doorverwijzing naar SIDN voor .nl) en bewaart registrar, status (`states`) en, als openbaar, de vervaldatum (.nl: niet openbaar). Rode melding bij inactive/quarantine/redemption/pending delete/hold, alleen voor niet-WNed-domeinen.
- Let op: het statusbestand geeft zonder sleutel expres een 404. Een 404 in de browser is dus goed.
- Op de lijst voor later: Moneybird, SEO-basis, licenties met vervaldatum.
- Koppeling met ftweb.nl (sinds 1.4.0, `includes/class-ftws-ftweb.php`): leest `ftw/v1/dashboard` van plugin ftweb-dashboard-koppeling (repo franktol-ftai/ftweb, header `X-FTWeb-Key`). Levert WNed-domeinen (alleen domain, status, expires; worden automatisch aan de domeinlijst toegevoegd; status 4 = actief en verlengt automatisch, 8 = opgezegd: grijs, verborgen achter filter 'Domeinen: actief', geen alarm), inkoopprijzen per extensie (WNed /prices, wijzigingen worden gemeld en gelogd in `ftweb_status_wned_price_log`), verwerkersovereenkomsten (match op e-mail, dan op naam; akkoord zet avg op ja met datum, handmatig 'ja' blijft) en prijzen (keuzelijst bij abonnementen). Opgehaald bij de domeincheck van 06:20 en via Instellingen. Formaat van WNed /domains is niet gedocumenteerd: de koppelplugin herkent gangbare veldnamen en geeft de gevonden veldnamen mee (zichtbaar in de status).
- Plugin blijft **alleen-lezen** op klantsites. Nooit iets toevoegen dat sites wijzigt.
- PHP 7.4-compatibel houden. WordPress-coding standards, alles escapen.
- Teksten in het Nederlands. Geen em-dashes in teksten.
- Versie ophogen op twee plekken (header + `FTWS_VERSION`). Frank maakt de release (tag `vX.Y.Z`, kleine v) en markeert hem als **Latest** (niet Release label "None"): de updater gebruikt /releases/latest. Releases aanmaken mag niet vanuit Claude-sessies. De Action bouwt de zip.
- Bij elke versie geef je Frank een korte tekst voor het veld Release notes (kopjes Nieuw / Verbeterd / Opgelost, korte bullets in gewone taal, geen em-dashes). Zet dezelfde tekst ook in `CHANGELOG.md`.
- Hosting-opties: SG Cloud, SG GoGeek, WNed, Kinsta (alleen lordsahara.com) = betaald hostingcontract bij Frank; Extern = andere partij. Veld `contract` heet in de interface Contentservice (ja/nee): updates, back-ups en monitoring horen standaard bij hosting; Contentservice = twee keer per jaar content verbeteren, geen nieuwe pagina's of plugins. Rapporttegel https toont een slotje ("ssl actief"); tegels twee per rij; snelheid als %, geen vervaldatum.
- Hostingherkenning (1.6.6): ingevulde hosting > geleerd per servernaam (`report.server.hostname`, statisch `report.hostname`; `FTWS_Hub::learn_hosting`) > `hosting_guess` van de agent. De gok op hostname ('sgvps' = Cloud, 'siteground' = GoGeek) is onbetrouwbaar: Cloud-servers kunnen ook 'siteground' in de naam hebben.
