# FTWeb Site Status

Alleen-lezen onderhoudsoverzicht voor alle WordPress-sites van FT Webdiensten.

- **Op elke klantsite:** levert een beveiligd rapport (updates, builder, hosting, PHP, beveiliging, mail, activiteit, techniek).
- **Op de hub (dashboard.ftweb.nl):** verzamelt alle rapporten, beoordeelt ze (rood/oranje/groen), toont een filterbaar dashboard met CSV-export, controleert domeinen (DNS, mail, SPF/DMARC, SSL, vervaldatum) en levert een tekstoverzicht voor Claude.

Installatie: zie `LEESMIJ.txt`.

## Updates

Sites werken zichzelf bij via GitHub-releases (Plugin Update Checker in `lib/`).

Nieuwe versie uitbrengen:

1. Verhoog de versie op **twee** plekken in `ftweb-site-status.php`: de header `Version:` en `FTWS_VERSION`.
2. Commit en push naar `main`.
3. Maak op GitHub een release met tag `vX.Y.Z` (zelfde nummer).
4. De GitHub Action bouwt `ftweb-site-status.zip` en hangt die aan de release.
5. Binnen 12 uur zien alle sites de update in WordPress (Plugins > Updates). Met automatische updates aan gaat het vanzelf.

### Privé-repo

Is de repo privé, zet dan op elke site in `wp-config.php`:

```php
define( 'FTWS_GITHUB_TOKEN', 'github_pat_...' );
```

Gebruik een *fine-grained* token met alleen **Contents: Read-only** op deze ene repo.
