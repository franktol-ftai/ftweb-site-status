# Changelog

## 1.8.2
- Rapport: nieuw veld "Bericht bovenaan" bij Instellingen. Dat bericht komt met de aanhef in een wit kader boven het rapport. Het gekleurde kader met de titel van het rapport houdt de vaste openingstekst. De persoonlijke noot bij een concept staat ook in het witte kader.
- Rapport: de knop bij de verwerkersovereenkomst heet nu "Verwerkersovereenkomst bekijken en bevestigen", net als in de uitnodigingsmail.

## 1.8.1
- Rapporten: "Gegevens verversen" bij één klant meet nu ook meteen de snelheid van diens sites opnieuw, zonder op de wachtrij te wachten.
- Rapporten: onder "Alleen voor jou" staat per site wanneer de snelheid is gemeten, met de scores, en of een nieuwere meting is mislukt (met de fout).
- Een mislukte meting verdringt de laatste goede meting niet meer.

## 1.8.0
- Op klantsites laadt de plugin alleen nog wat de agent nodig heeft. Hub, domeinen, uptime, klanten, rapporten, PageSpeed, cookies, geschiedenis en de voorkant worden pas geladen op de hub (of als ze echt nodig zijn). De beheerklasse en de updatechecker laden alleen in het beheer, bij WP-cron en WP-CLI. Gemeten op een testsite bij een gewoon paginabezoek: 3 in plaats van 37 bestanden; zonder OPcache 0,08 MB in plaats van 3,1 MB, met OPcache vrijwel 0 in plaats van 0,4 MB.
- De agent houdt het piekgeheugen van gewone paginabezoeken bij (per dag, 7 dagen) en legt een geheugenfout ("Allowed memory size") vast met tijd en pagina. Te zien bij Details onder PHP-geheugen.
- Hub: oranje signaal als een site boven 80% van memory_limit komt, rood als het geheugen de afgelopen 7 dagen op is geweest.

## 1.7.1
- Rapport: tussen de tegels zit nu ook horizontaal 8 px ruimte, net als verticaal.
- Rapport: slotzin van de Contentservice-kaart aangepast ("Contentservice is mogelijk voor € 19,00 per maand (ex btw). Meteen regelen?").

## 1.7.0
- Rapport: de tegel "https geldig tot" is vervangen door een slotje met "ssl actief".
- Rapport: snelheid staat als percentage (100%) en de tegels staan twee per rij, zodat ze ook op een telefoon goed passen.
- Rapport: de kaart "Onderhoud uit handen geven" is vervangen door de Contentservice. Updates, back-ups en monitoring horen standaard bij de hosting; de Contentservice is twee keer per jaar de inhoud verbeteren. De kaart verschijnt alleen als jij de site host, en ook bij statische sites.
- Het veld Onderhoudscontract heet nu Contentservice (ja/nee). Bestaande waarden blijven staan.
- Prijs op de kaart komt van een prijs op ftweb.nl met "content" in de naam. Zonder zo'n prijs staat er geen bedrag.

## 1.6.9
### Verbeterd
- Kaarten: het gekleurde bolletje voor de naam is weg (de gekleurde rand links blijft), zodat er vooral op mobiel meer ruimte is

### Opgelost
- De inkoopprijs van WNed stond ook bij domeinen die niet bij WNed geregistreerd zijn (op basis van de extensie). Die zie je nu alleen nog bij domeinen die echt bij WNed staan

## 1.6.8
### Nieuw
- Domeinen die niet via WNed lopen: het dashboard haalt bij de registry op bij welke registrar het domein staat en wat de status is. Je ziet een label "Registratie …" op de kaart en de details bij Registratie. Bij .nl-domeinen is de vervaldatum niet openbaar; staat een domein bij de registry op inactief, quarantaine of opheffing, dan krijg je een rode melding

## 1.6.7
### Nieuw
- Domeinen met alleen een registratie (geen website) krijgen de soort "Domeinregistratie" met het label "Geen hosting" en een eigen filterknop. Stel het in bij het domein (Soort: Domeinregistratie), of het dashboard herkent het zelf aan een standaardpagina van de server. Geen meldingen meer over website, SSL en DNS bij die domeinen

### Verbeterd
- Labels op de kaart: "Hosting …" voor de server en "Registratie WNed" voor de domeinregistratie, zodat er niet meer twee keer "WNed" staat
- Doorverwijzingen worden beter herkend: werkt https niet, dan probeert de check ook http, en doorverwijzingen in de pagina zelf (meta refresh of JavaScript) tellen ook mee. Werkt een doorverwijzing alleen via http, dan krijg je daar een oranje melding over

## 1.6.6
### Verbeterd
- Maandrapport: de advieskaart voor een nieuwe website sluit af met "Wil je weten wat de mogelijkheden zijn? Beantwoord deze mail, dan neem ik contact met je op."

### Opgelost
- Sites op SiteGround Cloud werden soms als SG GoGeek herkend. Vul bij één site per Cloud-server de hosting in (SG Cloud); alle andere sites op dezelfde server krijgen dan automatisch dezelfde hosting. Een ingevulde hosting gaat altijd voor

## 1.6.5
### Opgelost
- Maandrapport: als je bij een site geen hosting hebt ingevuld, gebruikt het rapport de hosting die het dashboard zelf herkent (zoals op de kaart). Daardoor ontbrak bijvoorbeeld de knop voor de verwerkersovereenkomst bij Molenbouwers

### Verbeterd
- De sitenaam linksboven in de zwarte WordPress-balk brengt je naar het dashboard op de voorkant (geheim adres), met "FTWeb Status" in het uitklapmenu

## 1.6.4
### Verbeterd
- Komt de knop voor de verwerkersovereenkomst niet in het rapport, dan staat onder "Alleen voor jou" waarom (geen uitnodiging gevonden, koppelplugin te oud, hosting op Extern, enzovoort)
- Instellingen > Koppeling met ftweb.nl toont de versie van de koppelplugin

## 1.6.3
### Opgelost
- Statische sites kregen na elke nieuwe versie de melding dat het statusbestand verouderd was, terwijl dat niet zo was. De melding komt nu alleen als het statusbestand zelf echt vervangen moet worden

### Verbeterd
- Maandrapport: witte achtergrond en pastelkleuren per soort kaart: groen als het goed gaat, lichtoranje bij aandachtspunten, lichtrood bij kritieke punten, lichtblauw voor je werk, het onderhoudsaanbod en je advies, grijsblauw voor de vaste onderdelen
- Maandrapport: aandachtspunten-kaart lichtgeel/oranje (#FFF8DC), duidelijker anders dan het lichtrood voor kritieke punten
- "Gegevens verversen" bij een concept controleert nu eerst de websites van die klant opnieuw en haalt de verwerkersovereenkomst opnieuw op bij ftweb.nl

## 1.6.2
### Verbeterd
- Maandrapport: kortere zin bij de verlenging ("Je abonnement … wordt verlengd op …")
- Maandrapport: advies voor een nieuwe website staat in een opvallende lichtpaarse kaart "Mijn advies: een nieuwe website", met uitleg waarom sleutelen aan het oude thema tijd en geld blijft kosten. De PHP-notitie verwijst ernaar
- Maandrapport: lichtere achtergrond van de mail

## 1.6.1
### Verbeterd
- Maandrapport: aandachtspunten zijn nu feitelijke notities, zonder aanbod eronder
- Maandrapport: lichtgroene kaart voor de aandachtspunten en lichtblauwe kaarten voor onderhoud en advies
- Bij hostingklanten noemt het rapport het hostingabonnement met de volgende verlengdatum in plaats van de domeinnaam
- Abonnementen: in plaats van een startdatum vul je nu de verlengdatum in als dag en maand (bijv. 01-04). Bestaande startdatums worden omgezet
- Updates staan niet meer in het rapport. Bij het nakijken zie je ze onder "Alleen voor jou", ook updates die een nieuwere PHP-versie vragen
- De PHP-notitie noemt sinds wanneer de versie geen beveiligingsupdates meer krijgt, en of er daardoor updates blijven liggen

### Nieuw
- Knop in het rapport naar de persoonlijke akkoordpagina voor de verwerkersovereenkomst (via ftweb.nl)
- Website-instelling "Nieuwe website adviseren": een aparte kaart in het rapport, en bij PHP de uitleg dat bijwerken zonder nieuwe site niet kan

### Opgelost
- Een privacypagina telt alleen als hij echt bereikbaar is; bij twijfel staat de gevonden link onder "Alleen voor jou"

## 1.6.0
### Nieuw
- Maandrapport per klant: elke 1e van de maand staan concepten klaar onder Rapporten (je krijgt een melding)
- Per rapport: wat goed gaat, wat er bijgehouden is (updates, nieuw certificaat), je logboek met bestede tijd, bereikbaarheid, snelheid en aandachtspunten in gewone taal met wat jij kunt doen
- Nakijken voor versturen: punten verbergen, persoonlijke noot, testmail naar jezelf, per klant of alles tegelijk versturen
- Snelheid per site (mobiel en desktop) via Google PageSpeed, met vergelijking met de vorige meting
- Het dashboard houdt nu bij wat er per site verandert (plugin- en WordPress-updates, PHP-versie, SSL-certificaat)
- Cookies en diensten van derden per site: homepage en contactpagina worden gescand op o.a. YouTube, Google Maps, Meta Pixel, LinkedIn, Hotjar, Google Analytics, reCAPTCHA en Google Fonts, met per dienst de cookies en of er toestemming nodig is
- Waarschuwing als er cookies zonder toestemming zijn en geen cookiemelding gevonden is; in het maandrapport staat welke diensten het zijn
- Klantkaart: keuze of de klant het maandrapport ontvangt
- Mail via je eigen mailbox (SMTP-gegevens in wp-config.php)

## 1.5.2
### Verbeterd
- Online of offline staat nu direct naast de domeinnaam: groen bolletje met "online", of rood doorgestreept rondje met "offline" (sinds wanneer staat in de tooltip)

## 1.5.1
### Opgelost
- Abonnement toevoegen: de keuzelijst met je prijzen staat nu boven de regel, zodat de velden weer onder de juiste kopjes staan

## 1.5.0
### Nieuw
- Dashboard op de voorkant, over het hele scherm, op een geheim adres (Instellingen > Dashboard op de voorkant)
- Inlogscherm verborgen: wp-login.php en wp-admin geven een foutpagina, behalve via het geheime adres. Werkt samen met een 2FA-plugin
- Opgezegde domeinen bij WNed zijn standaard verborgen. Nieuw filter: Domeinen actief, alle of opgezegd
- Inkoopprijs per domein (van WNed) in de details, met een melding als een inkoopprijs verandert
- Statische sites: privacypagina, cookiebanner en tracking worden herkend op de homepage

### Verbeterd
- Actieve WNed-domeinen verlengen automatisch: de vervaldatum geeft geen oranje of rood meer
- Opgezegde domeinen geven geen alarm meer en tellen niet mee in de tegels
- Het dagelijkse rapport noemt opgezegde domeinen apart en meldt gewijzigde inkoopprijzen

## 1.4.0
### Nieuw
- Koppeling met ftweb.nl (Instellingen > Koppeling met ftweb.nl)
- Domeinen bij WNed komen automatisch in het overzicht, met vervaldatum, status en of ze automatisch verlengen
- Waarschuwing als een domein binnen 30 dagen verloopt en niet automatisch verlengt, rood bij verlopen of een afwijkende status bij WNed
- Verwerkersovereenkomst springt automatisch op "getekend" met datum zodra de klant akkoord gaf op ftweb.nl; uitgenodigde klanten zie je als "uitgenodigd"
- Bij abonnementen kies je uit je eigen prijzen van ftweb.nl (hosting, contentservice, modules)

### Verbeterd
- Verlopen domeinen tonen "domein verlopen" in plaats van een negatief aantal dagen

## 1.3.0
### Nieuw
- Overzicht als kaarten met een gekleurde rand (groen, oranje, rood) in plaats van een tabel
- Nieuw kleurenthema: lavendel en blauw, met crème en zalmroze voor klant- en abonnementsblokken
- Tegels bovenaan met o.a. de abonnementsomzet per maand
- Filterknoppen per soort met aantallen, sorteren op urgentie, gezondheid, domein, klant, klantnummer of omzet
- Abonnementen per website en domein: type, omschrijving, bedrag (excl. btw), periode en startdatum
- Nieuw tabblad Abonnementen met totalen per maand en per jaar, filters en CSV-export

### Verbeterd
- Details per kaart overzichtelijker: signalen, domein & mail, klant, abonnementen en logboek
