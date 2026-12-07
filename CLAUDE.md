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
- `includes/class-ftws-static.php`: statusbestand `ftweb-status.php` voor statische sites (genereren, uitlezen, bestandsmanifest vergelijken). Hub-regel met URL die eindigt op een `.php`-bestand (naam vrij, niet /wp-…) = statische site.
- `includes/class-ftws-uptime.php`: bereikbaarheid elke 15 min, melding na 2 mislukte checks en bij herstel.
- `includes/class-ftws-alerts.php`: meldingen per mail en optioneel ntfy-push.
- `includes/class-ftws-ftweb.php`: koppeling met ftweb.nl (zie Afspraken).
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
- Verzamellijst voor 1.4.1 (nog niet bouwen, Frank bundelt eerst):
  - Statische sites: dashboard leest de homepage en herkent privacypagina (link naar privacy*) en cookiebanner (Complianz, Cookiebot, CookieYes, eigen *consent*.js). Geen nieuw statusbestand nodig; handmatige invoer gaat voor.
  - Opgezegde domeinen bij WNed (11 stuks): standaard verbergen. Filter "Actief" (standaard) / "Alle domeinen" / "Opgezegd". Opgezegd = geen rood/oranje signalen, niet in de tegels en tellingen, grijze kaart. WNed geeft de status als nummer: 4 = actief, 8 = opgezegd/verlopen (academiademisterios.com). Andere nummers nog onbekend: tonen als 'status N' zonder alarm. WNed /domains geeft alleen: domain, status, expires (geen auto_renew, geen prijs). Volgens Frank verlengen alle WNed-domeinen automatisch tot opzegging: actieve WNed-domeinen (status 4) behandelen als auto_renew = true (vervaldatum alleen als info, geen oranje/rood). Uitzondering mogelijk: franktol.nl (via de API gekocht), Frank vraagt dat na bij WNed. Inkoopprijs per extensie via WNed /prices in de koppelplugin op ftweb.nl (Frank: ja). Tonen per domein naast het abonnementsbedrag, vorige prijzen bewaren en bij een wijziging een melding geven (signaal + mail/ntfy: '.nl inkoop van X naar Y'). Formaat van /prices onbekend: veldnamen tonen zoals bij /domains.
  - Dashboard op de voorkant (groot, mogelijk 1.5.0): volledig scherm op een geheim pad (bijv. /<lange-willekeurige-string>/, instelbaar). Uitgelogd: overal 404/403, alleen op het geheime pad een inlogscherm. wp-login.php alleen bereikbaar met een cookie die het geheime pad zet (zoals WPS Hide Login), zodat 2FA-plugins blijven werken. Admin-versie blijft bestaan (zelfde JS). Combineren met mu-plugin ftweb-verberg-site.php.
  - 2FA: Frank installeert zelf een plugin (advies: Two Factor van WordPress.org of Wordfence Login Security). Nagaan dat de geheime login ermee samenwerkt.
  - Let op: het statusbestand geeft zonder sleutel expres een 404. Een 404 in de browser is dus goed.
- Op de lijst voor later: maandrapport voor klanten, Moneybird, PageSpeed/SEO-basis, geschiedenis, licenties met vervaldatum.
- Koppeling met ftweb.nl (sinds 1.4.0, `includes/class-ftws-ftweb.php`): leest `ftw/v1/dashboard` van plugin ftweb-dashboard-koppeling (repo franktol-ftai/ftweb, header `X-FTWeb-Key`). Levert WNed-domeinen (vervaldatum, status, auto_renew, inkoopprijs; worden automatisch aan de domeinlijst toegevoegd), verwerkersovereenkomsten (match op e-mail, dan op naam; akkoord zet avg op ja met datum, handmatig 'ja' blijft) en prijzen (keuzelijst bij abonnementen). Opgehaald bij de domeincheck van 06:20 en via Instellingen. Formaat van WNed /domains is niet gedocumenteerd: de koppelplugin herkent gangbare veldnamen en geeft de gevonden veldnamen mee (zichtbaar in de status).
- Plugin blijft **alleen-lezen** op klantsites. Nooit iets toevoegen dat sites wijzigt.
- PHP 7.4-compatibel houden. WordPress-coding standards, alles escapen.
- Teksten in het Nederlands. Geen em-dashes in teksten.
- Versie ophogen op twee plekken (header + `FTWS_VERSION`). Frank maakt de release (tag `vX.Y.Z`, kleine v) en markeert hem als **Latest** (niet Release label "None"): de updater gebruikt /releases/latest. Releases aanmaken mag niet vanuit Claude-sessies. De Action bouwt de zip.
- Bij elke versie geef je Frank een korte tekst voor het veld Release notes (kopjes Nieuw / Verbeterd / Opgelost, korte bullets in gewone taal, geen em-dashes). Zet dezelfde tekst ook in `CHANGELOG.md`.
- Hosting-opties: SG Cloud, SG GoGeek, WNed, Kinsta (alleen lordsahara.com) = betaald hostingcontract bij Frank; Extern = andere partij. Onderhoudscontract is apart (ja/nee).
