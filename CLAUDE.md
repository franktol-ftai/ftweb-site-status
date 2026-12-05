# FTWeb Site Status, notities voor Claude

WordPress-plugin van Frank (FT Webdiensten, ftweb.nl). Eén plugin, twee rollen:
agent op elke klantsite (~30-40 sites) en hub op dashboard.ftweb.nl.

## Structuur
- `ftweb-site-status.php`: bootstrap, constanten, GitHub-updater (PUC v6 in `lib/`).
- `includes/class-ftws-agent.php`: rapport per site, REST `ftweb-status/v1/report` (header `X-FTWeb-Key`).
- `includes/class-ftws-hub.php`: ophalen (parallel, batches van 10), beoordelen, REST `ftweb-status/v1/hub` (param `key`, platte tekst of `format=json`).
- `includes/class-ftws-domains.php`: DNS/MX/SPF/DMARC/SSL/RDAP per domein.
- `includes/class-ftws-admin.php`: instellingen, hub-dashboard (tabs), cron (06:00 sites, 06:20 domeinen).
- `assets/hub.js`: dashboard met filters en CSV; alle tekst via textContent.

## Afspraken
- Plugin blijft **alleen-lezen** op klantsites. Nooit iets toevoegen dat sites wijzigt.
- PHP 7.4-compatibel houden. WordPress-coding standards, alles escapen.
- Teksten in het Nederlands. Geen em-dashes in teksten.
- Versie ophogen op twee plekken (header + `FTWS_VERSION`), dan release met tag `vX.Y.Z`; de Action bouwt de zip.
- Hosting-opties: SG Cloud, SG GoGeek, WNed, Kinsta (alleen lordsahara.com).
