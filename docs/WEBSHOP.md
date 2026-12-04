# Webshop (WooCommerce)

De backoffice is de baas over producten, prijzen en beschikbaarheid; WooCommerce volgt. Er wordt
**niets** naar de shop geschreven zolang onder Systeem → Webshop de schakelaar **Schrijven naar de
webshop** uit staat. Tot die tijd is elke sync een proefrun die alleen laat zien wat er zou veranderen.

## De vier stromen

| Stroom | Wanneer | Richting | Wat |
|---|---|---|---|
| 1. Ophalen en koppelen | Handmatig, daarna elke nacht 02:15 | Woo → backoffice | Alle producten in de spiegel (`woo_products`), elk met een status: te koppelen, gekoppeld, geen EAN, EAN dubbel, variabel. "Koppeling uitvoeren" koppelt de schone. |
| 2. Prijs en beschikbaarheid | Na elke geslaagde leveranciersimport, na een prijswijziging en 's nachts | backoffice → Woo | Alleen wat verschilt, in batches van 100. |
| 3. Webhooks | Direct | Woo → backoffice | Product gewijzigd in WordPress → spiegel bijgewerkt; een veld dat de backoffice bezit wordt een sync-conflict. Bestellingen met campagne-herkomst. |
| 4. Nachtelijke controle | 02:15 | beide | Alles ophalen, rapport bijwerken, conflicten zoeken, daarna stroom 2. |

## Beschikbaarheid in de shop

| Backoffice | `stock_status` | `_mp_stock_label` |
|---|---|---|
| ruim (meer dan 5 bij één leverancier) | `instock` | Ruim op voorraad |
| beperkt (1–5) | `instock` | Beperkt op voorraad |
| leverbaar (geen voorraad bekend, wel op een prijslijst met "Ga uit van leverbaar", zoals Midwich) | `instock` | Leverbaar |
| nalevering (0, met verse lijst) | `onbackorder` | Op nalevering (+ `_mp_stock_next_date`) |
| onbekend (geen verse lijst of geen leverancier) | ongewijzigd | leeg |

Het thema kan `_mp_stock_label` en `_mp_stock_next_date` tonen. Staat bij een product "Voorraad
beheren" aan in WooCommerce, dan zet de sync dat uit; anders negeert WooCommerce de voorraadstatus.

## Conflicten

Een conflict is een veld dat de backoffice heeft gestuurd en dat daarna in WooCommerce op een andere
waarde is gezet. De echo van de eigen update is nooit een conflict. De taak geeft twee keuzes:
**Backofficewaarde terugzetten** of **Webshopprijs overnemen**. Zolang de taak open staat, slaat de
sync dat product over.

## Instellen (eerst staging)

1. WordPress → WooCommerce → Instellingen → Geavanceerd → REST API: sleutel met rechten
   **Lezen/Schrijven**, gekoppeld aan een beheerder.
2. Backoffice → Systeem → Webshop: consumer key en secret invullen, **Verbinding testen**.
3. **Producten ophalen**, daarna Webshop → Koppelrapport bekijken.
4. **Koppeling uitvoeren**: producten met een unieke EAN worden gekoppeld; de huidige shopprijs is
   het startpunt.
5. **Proefrun bijwerken** en de run onder Werk → Runs lezen: dit zou er veranderen.
6. Webhookgeheim kiezen en invullen; in WooCommerce → Webhooks vier webhooks met de getoonde
   bezorg-URL, API v3: Product bijgewerkt, Product aangemaakt, Product verwijderd, Bestelling aangemaakt.
7. Pas dan **Schrijven naar de webshop** aanzetten.

## Producten zonder EAN

Sommige producten hebben bewust geen EAN: samengestelde producten (zoals een thuiswerkset), merken zonder EAN (Astrogate, eShare) en oude producten die weg moeten (de garantie-uitbreidingen van Ctouch). In het koppelrapport kies je bij zo'n product **Zonder EAN koppelen** (of voor een selectie in één keer), met een reden:

| Reden | Wat er gebeurt |
|---|---|
| Samengesteld product | Gekoppeld op SKU, prijs stel je zelf in. |
| Merk zonder EAN | Gekoppeld op SKU. Komt het merk later via Odoo, dan wordt de Odoo-artikelcode de sleutel. |
| Uitfaseren | Komt meteen onder Producten → "Uitfaseren?". Daar kies je Uitfaseren en daarna Archiveren; de pagina stuurt dan door. Er wordt niets verwijderd. |

Deze producten blijven **Leverbaar**: geen distributeur kent ze, dus de sync laat de beschikbaarheid met rust. Ze verdwijnen uit "Geen EAN" en blijven gekoppeld bij een nieuwe ophaalronde. Er wordt niets in de webshop veranderd.

## Minimummarge

Elke nacht (04:15) en na het inlezen van een prijslijst rekent de backoffice per gekoppeld product de marge uit op de **afgesproken inkoop**: een bid- of inkoopprijs uit een prijslijst, of de adviesprijs min de merkkorting (Merkafspraken). Distributeursprijzen tellen hier niet mee: door bids kloppen die zelden. Producten met alleen een distributeursprijs worden niet beoordeeld; de taak noemt hoeveel het er zijn.

Onder de minimummarge (Instellingen → Marge, standaard 10%, dezelfde als voor offertes):

- één taak "Prijsafwijking": "N producten onder 10% marge";
- tabblad **Marge te laag** onder Producten, met in de margekolom de afgesproken marge en de adviesprijs.

Per product (of selectie): **Prijs naar adviesprijs** (de webshopprijs wordt de adviesprijs; gaat met de sync naar de shop als schrijven aan staat), zelf de prijs aanpassen, of **Lage marge accepteren** (niet meer gemeld totdat de afgesproken inkoop verandert).

## Andere EAN's bij leveranciers

Fabrikanten gebruiken vaak meerdere EAN's per model (per regio of verpakking). Een distributeur voert een
product dan soms onder een andere EAN dan de shop. Bij elke sync zoekt de backoffice daarom ook op
**artikelnummer (SKU) plus merk** en onthoudt de gevonden EAN's per product ("Bij leveranciers ook als: …" op
het productscherm). Voorraad (de beste stand), inkoop (de laagste) en de levenscycluscontrole kijken naar alle
EAN's van een product. Een gelijk artikelnummer van een ander merk telt niet mee.

## Waar de EAN gelezen wordt

Op volgorde: het GTIN-veld (`global_unique_id`, WooCommerce 9.2+), een attribuut met de naam
EAN / EAN nummer / GTIN / Barcode, of een metaveld (`_ean`, `_wpm_gtin_code`, `_alg_ean`,
`hwp_product_gtin`, `_ts_gtin`, …).

## Bestellingen en klantgegevens

Besluit van 4 december 2026: **persoonsgegevens blijven in WooCommerce.** Per bestelling bewaart de backoffice
alleen nummer, status, totaal, bedrijfsnaam, regels, herkomst (UTM, landingspagina, gclid) en:

- het **klantnummer** van WooCommerce (bij een account);
- een **klantsleutel**: een HMAC van het e-mailadres met een geheim van de backoffice. Hetzelfde adres geeft
  altijd dezelfde sleutel, zodat herhaalaankopen herkend worden, ook van gasten. Het e-mailadres is er niet uit
  terug te rekenen.

Geen namen, e-mailadressen, telefoonnummers of adressen. Al bij binnenkomst van de webhook wordt de bestelling
uitgekleed, zodat er ook in de wachtrij (en bij een mislukte job) niets persoonlijks staat. Een scherm dat de klant
moet tonen, haalt die gegevens op dat moment uit WooCommerce en slaat ze niet op. Oudere bestellingen krijgen
klantnummer en sleutel met **Klantsleutels aanvullen** (Systeem → Webshop; leest de shop alleen).

Uitzondering: offertes bevatten contactnaam en e-mailadres (besluit van 4 december 2026).

## Productinhoud (fase 4)

De backoffice beheert ook de inhoud van producten: naam, korte omschrijving en omschrijving,
afbeeldingen, specificaties (WooCommerce-attributen), categorieën en Yoast-SEO (besluit van
28 november 2026).

**Overnemen.** Wordt een product gekoppeld, dan neemt de backoffice eenmalig de inhoud over die al in
de shop staat. Dat gebeurt na "Koppeling uitvoeren", na het overnemen van een EAN-voorstel en bij
de nachtelijke controle. Producten met eigen inhoud worden nooit overschreven. Voor de SEO-velden
is de WordPress-plugin `wordpress/mp-backoffice-bridge` nodig.

**Bewerken.** Wie de inhoud wijzigt, maakt er een *concept* van. Pas met **Publiceren** gaat de
nieuwe inhoud naar de webshop en vervangt die wat daar staat. Een prijswijziging gaat wel meteen
naar de shop, ook zonder publiceren.

**Afbeeldingen.** Afbeeldingen die al in de shop staan, gaan mee met hun id en worden niet opnieuw
geüpload. Een nieuwe afbeelding geef je op als URL; WooCommerce downloadt hem bij het publiceren.

**Specificaties.** Globale attributen (pa_*) houden hun id, eigen attributen gaan op naam.

**Nieuw product.** Kies bij een leveranciersartikel **Toevoegen aan webshop**. Er ontstaat dan een
concept in de backoffice. Vul de prijs en de inhoud aan en kies **Publiceren in de webshop**. Het
product wordt aangemaakt met SKU, prijs en EAN (GTIN), en daarna krijgt het meteen de juiste
beschikbaarheid.

## AI-teksten: voorstellen en eigen stijl

**Voorstellen naast het origineel.** De AI overschrijft geen tekst die er al staat. Een leeg veld
vult hij direct (het product wordt een concept). Voor een veld met tekst maakt hij een **voorstel**.
Onder Webshop → **AI-voorstellen** staat het huidige veld naast het voorstel. De omschrijving zie je
zoals die eruit komt te zien; bij SEO-velden staat het aantal tekens. Je kiest per voorstel of in bulk
**Overnemen** of **Laten staan**. Op het productscherm staan alle voorstellen van dat product onder de
knop **AI-voorstellen (N)**, met **Alles overnemen**. Overnemen maakt een concept; publiceren doe je
daarna. Bij een nieuwe AI-run vervangt het nieuwe voorstel een open voorstel voor hetzelfde veld. De
oude tekst blijft in de wijzigingsgeschiedenis.

**Eigen SEO als voorbeeld.** Bij het schrijven van SEO krijgt de AI tot 5 voorbeelden mee van
SEO-titels, metabeschrijvingen en focus keyphrases die jullie zelf schreven. Die komen uit **SEO
herstellen**. Voorbeelden van hetzelfde merk gaan voor, daarna die uit dezelfde categorie. De AI
volgt de stijl, opbouw en lengte en neemt geen tekst letterlijk over. Uit te zetten onder
Instellingen → AI-teksten → **Eigen SEO als voorbeeld meegeven**.

## SEO-indicatie

Elk product krijgt een SEO-score van 0 tot 100, zoals de stoplichten van Yoast. 75 of meer is
**Goed**, 45 tot 74 is **Kan beter** en lager is **Slecht**. De score zegt of de teksten goed
zijn opgezet voor zoekmachines, niet of het product echt gevonden wordt. Dat laat Search Console
zien (fase 8).

| Controle | Goed |
|---|---|
| Focus keyphrase | ingevuld, hoogstens 4 woorden |
| Keyphrase uniek | geen ander product (behalve gearchiveerde) heeft dezelfde |
| SEO-titel | 40–60 tekens, begint met de keyphrase, uniek |
| Metabeschrijving | 120–156 tekens, met de keyphrase |
| Omschrijving | minstens 200 woorden, keyphrase in de eerste alinea, dichtheid 0,5–3%, tussenkoppen |
| URL | bevat de woorden van de keyphrase (alleen een tip: een URL wijzigen kost een doorverwijzing) |

De score wordt bijgewerkt zodra een van deze teksten verandert, en elke nacht met de
inhoudscontrole voor alle producten, want een dubbele keyphrase hangt ook van andere producten af.
In Producten staat de kolom **SEO** (de tooltip noemt wat beter kan) en het filter
**SEO-indicatie**, ook op **Keyphrase dubbel**. Het productscherm toont alle controles met uitleg. Bij
een AI-voorstel zie je de score nu en met het voorstel. De AI krijgt dezelfde regels mee en de
keyphrases die andere producten van dat merk al gebruiken.

## Tekstopbouw per productgroep

Onder Webshop → **Tekstopbouw** staat per productgroep hoe een omschrijving is opgebouwd: welke
koppen er komen en wat eronder hoort. De AI volgt die opbouw. Er zijn vier startsjablonen: Montage,
Projectoren, Videoconferencing en Displays. Elk sjabloon heeft de regel dat de AI een onderdeel
alleen noemt als de gegevens het noemen, en anders de kop weglaat.

Welk sjabloon geldt:
1. **Gekoppelde webshopcategorie.** Subcategorieën horen erbij. Past een product in meer
   sjablonen, dan wint de diepste categorie.
2. **Reservewoorden.** Voor producten zonder webshopcategorie, zoals nieuwe concepten: woorden in de
   categorie van Icecat of de distributeur, bijvoorbeeld "steun" of "projector". Het eerste sjabloon
   in de lijst met een passend woord wint, dus de volgorde telt: Montage staat boven Displays.
3. **Anders** de standaardopbouw: Productbeschrijving, Belangrijkste kenmerken, Technische toelichting.

Het productscherm toont welk sjabloon geldt; de AI-run noemt het ook. Koppel na de deploy de
categorieën aan de sjablonen; tot die tijd werken alleen de reservewoorden.

## Ons advies (fase 4f)

De basis (omschrijving, kenmerken, specificaties) mag uit AI komen: die is feitelijk en goed te
vergelijken. **Ons advies** komt nooit van de AI. Het zegt in jullie eigen woorden waarom je een
product aanraadt voor een doel, en waarvoor juist niet (besluit van 3 december 2026).

- **Schrijven.** Webshop → **Ons advies**, of op een product de knop **Ons advies**. Je schrijft
  gewoon tekst: een lege regel is een nieuwe alinea, "- " is een opsommingsteken. Inspreken kan ook
  (Windows: Win+H). Hulpvragen staan bij het veld. **Taal nakijken** laat de AI alleen spelling en
  zinsbouw verbeteren, zonder iets toe te voegen of de toon te veranderen.
- **Eén advies voor een serie.** Een advies kan aan veel producten hangen. In Producten filteren
  (bijv. op merk), selecteren en dan **Advies koppelen**. Een product kan ook een eigen advies
  krijgen; het meest specifieke advies (met de minste producten) staat dan bovenaan.
- **Doel.** Met een doel wordt de kop in de shop "Ons advies voor digital signage"; zonder doel
  is het "Ons advies".
- **Overzicht.** Het filter **Ons advies: zonder** in Producten toont waar nog geen advies is.
- **In de shop.** Het advies gaat mee bij het publiceren (`_mp_advice`). De brug-plugin vanaf
  versie 1.4.0 toont het als eigen blok met naam: onder de productsamenvatting, als tabblad of via
  de shortcode `[mp_advies]`. Dit zet je aan onder WooCommerce → Instellingen → Producten → Voorraad
  → "Ons advies tonen".

**Minder AI-taal.** Onder Instellingen → AI-teksten staat een lijst met woorden die als AI klinken,
zoals "naadloos", "ideale keuze" en "of je nu". De AI mag ze niet gebruiken en de inhoudscontrole
markeert ze als "Klinkt als AI". De lijst is aan te vullen.

## Levenscyclus (fase 4e)

Er wordt nooit iets verwijderd (besluit van 27 november 2026). Een product gaat van actief naar
uitgefaseerd en daarna naar gearchiveerd. Elke stap met gevolgen voor de shop wacht op iemand die
op een knop drukt.

| Stap | Wanneer | In de shop |
|---|---|---|
| **Voorstel** | Dagelijks om 04:00: geen enkele leverancier voert het product nog, of alleen als end of life, en dat al 14 dagen (Instellingen: `lifecycle.days_before_proposal`). Of het staat niet meer op een assortimentslijst van de fabrikant. | niets |
| **Uitfaseren** (fase A) | Knop of bulkactie, met een opvolger als die er is. De backoffice stelt de opvolger van de leverancier voor. | Uit catalogus en zoeken; de pagina blijft. Is er voorraad bij een leverancier: gewoon bestelbaar. Zonder voorraad: "Niet meer leverbaar" (uitverkocht), met een link naar de opvolger. |
| **Archiveren** (fase B) | Na 6 maanden een voorstel (`lifecycle.months_before_archive`), daarna de knop. | De pagina stuurt met een 301 door naar de opvolger, of anders naar de categorie. Dat doet de brug-plugin vanaf versie 1.3.0. |
| **Weer actief maken** | Altijd mogelijk. | Alles terug zoals het was. |

Producten op een prijslijst met "Ga uit van leverbaar" (Midwich) worden niet voorgesteld. Eén
taak houdt bij hoeveel producten wachten. In Producten staan de tabbladen **Uitfaseren?**,
**Uitgefaseerd**, **Archiveren?** en **Gearchiveerd**.

**Assortimentslijsten.** Lees de lijst van de fabrikant in als prijslijst, met "Assortimentslijst
van de fabrikant" aangevinkt. Het scherm van de lijst toont dan:
- **Niet meer op de lijst (N):** producten van dat merk in de shop die niet op de lijst staan. Met
  één klik worden het voorstellen om uit te faseren.
- **Nieuw op de lijst (N):** producten met een EAN die de backoffice nog niet kent. Aangevinkte
  producten worden concepten, gevuld met Icecat en AI.

## SEO herstellen uit de oude site

Bij de overstap naar de nieuwe site zijn de Yoast-velden leeggeraakt. Webshop → **SEO herstellen**
haalt ze terug van de oude site, die nog draait.

1. **Op de oude site:** installeer de brug-plugin en maak een REST API-sleutel met rechten "Lezen".
2. **In de backoffice:** vul onder Systeem → Instellingen → **SEO herstellen** het adres van de oude
   site en de sleutel in.
3. **Ophalen en herstellen.** Elk oud product wordt gekoppeld op SKU, dan op EAN, dan op URL-naam en
   dan op exacte naam. Alleen lege velden worden gevuld (SEO-titel, metabeschrijving, focus
   keyphrase). Die producten worden concepten.
4. **Publiceren.** Ga naar Producten, filter op Inhoud: Concept, selecteer alles en kies Publiceren.
5. **Aanvullen met AI.** Wat niet terugkomt, laat je schrijven met de bulkactie "Teksten schrijven
   met AI", met alleen SEO en "Alleen producten zonder SEO-titel".

De oude site wordt alleen gelezen, nooit gewijzigd. De tabbladen tonen per resultaat wat er
gebeurde: hersteld, deels hersteld, nieuwe site had al SEO, oude site had geen SEO, niet gekoppeld.
