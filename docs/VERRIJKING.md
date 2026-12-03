# Verrijking (fase 4) — uitgangspunt

Afgeleid uit de n8n-workflow *Nieuw Product - Icecat - AI* (februari 2026, gemarkeerd als "Buiten
gebruik"). Dit is het vertrekpunt voor fase 4; de nieuwe opzet neemt de mapping over, maar niet de manier
van werken (zie *Lessen*).

## Oude stroom

1. WooCommerce-webhook *product aangemaakt* → n8n.
2. EAN uit het eerste Woo-attribuut (`attributes[0].options[0]`). Geen EAN → stop.
3. Icecat Live API (Open Icecat, Nederlands):
   `https://live.icecat.biz/api?lang=NL&shopname=provisionav&GTIN=<EAN>&content=`
   Bij `msg != OK` stopt de verrijking; een terugval naar een AI-model stond uitgeschakeld.
4. Icecat-kenmerken omzetten naar Woo-attributen (tabel hieronder).
5. Fabrikantpagina zoeken via SerpAPI (Google NL, "merk + productnaam + product"): het eerste
   resultaat waarvan de link de merknaam bevat.
6. OpenAI (GPT-5.1, JSON-uitvoer) schrijft productomschrijving, SEO-titel, meta-omschrijving en
   focus keyphrase (prompt hieronder).
7. Direct naar WooCommerce (PUT product): naam, slug, omschrijving, korte omschrijving, sku, externe
   URL, afbeeldingen, attributen en Yoast-velden. Mislukken de afbeeldingen, dan nogmaals zonder.

## Velden uit Icecat

| Woo-veld | Icecat |
|---|---|
| naam | `GeneralInfo.TitleInfo.GeneratedIntTitle` |
| slug | `GeneralInfo.TitleInfo.GeneratedLocalTitle.Value` |
| omschrijving (invoer voor AI) | `GeneralInfo.SummaryDescription.LongSummaryDescription` |
| korte omschrijving | `GeneralInfo.SummaryDescription.ShortSummaryDescription` |
| merk (Yoast primary brand) | `GeneralInfo.BrandInfo.BrandName` |
| sku | `GeneralInfo.BrandPartCode` |
| externe URL | `Multimedia[0].URL` |
| afbeeldingen | `Image.HighPic` + `Gallery[1..4].Pic` |
| bulletpoints (invoer voor AI) | `GeneralInfo.GeneratedBulletPoints.Values` |
| categorie (invoer voor AI) | `GeneralInfo.Category.Name.Value` |

## Attributen

Icecat-kenmerken (Nederlandse namen, `PresentationValue`) naar Woo-attributen. Bij meerdere namen telt
de eerste die gevuld is; "samengevoegd" combineert de waarden als `naam: waarde | naam: waarde`.

| Woo-attribuut | Icecat-kenmerk(en) |
|---|---|
| Resolutie | Resolutie, Projector native resolution |
| Aspect Ratio | Oorspronkelijke beeldverhouding |
| Helderheid | Helderheid, Projector helderheid |
| Beelddiagonaal | Beeldschermdiagonaal |
| HD type | HD type |
| Display technologie | Display technologie |
| Beeldscherm vorm | Beeldscherm vorm |
| Kijkhoek (samengevoegd) | Kijkhoek, horizontaal · Kijkhoek, verticaal |
| VESA maat | Paneelmontage-interface |
| Projectietechnologie | Projectietechnologie |
| Throw ratio | Throw ratio |
| Keystone (samengevoegd) | Keystone correctie, horizontaal · Keystone correctie, verticaal |
| Type lichtbron | Type lichtbron |
| Levensduur lichtbron | Levensduur van de lichtbron |
| Levensduur lichtbron (eco) | Levensduur van de lichtbron (besparingsmodus) |
| Projectie-afstand (samengevoegd) | Projectie-afstand objectief · Projectie afstand (breed) · Projectie afstand (tele) |
| Stroomverbruik (typisch) | Stroomverbruik (typisch) |
| Stroomverbruik (standby) | Stroomverbruik (in standby) |
| Energielabel | Energie-efficiëntieklasse (SDR) |
| Netwerk (samengevoegd) | Ethernet LAN · Wifi · Wi-Fi-standaarden |
| Kleur | Kleur van het product |
| Breedte | Breedte ( zonder voet ), Breedte apparaat (met standaard), Breedte |
| Hoogte | Hoogte (zonder voet ), Hoogte apparaat (met standaard), Hoogte |
| Diepte | Diepte ( zonder voet ), Diepte apparaat (met standaard), Diepte |
| Gewicht | Gewicht (zonder voet), Gewicht (met standaard), Gewicht |
| Audio (samengevoegd) | Aantal luidsprekers / Aantal ingebouwde luidsprekers, Gemiddeld vermogen, Audio-uitgangskanalen, Ingebouwde audio decoders, Geluidsmodi, eARC, ARC |
| EAN nummer | EAN uit WooCommerce |

## AI-prompt (samengevat)

Rol: technische contentspecialist en SEO-expert, neutraal en feitelijk, correct Nederlands, alleen op
basis van de aangeleverde data. Uitvoer als JSON:

- `html_description`: `<h2>Productbeschrijving</h2>` + samenvatting, `<h3>Belangrijkste kenmerken</h3>`
  met 3 bullets, `<h3>Technische toelichting</h3>`, plus een link naar de fabrikantpagina;
- `seo_title` (≤ 60 tekens) en `seo_description` (≤ 160 tekens), beide met de focus keyphrase;
- `focus_keyphrase` (2–5 woorden, letterlijk in de productdata) en `seo_keyword`.

Invoer: productnaam, fabrikantomschrijving, bulletpoints, attributen, categorie, fabrikant-URL.
Yoast-velden: `_yoast_wpseo_title`, `_yoast_wpseo_metadesc`, `_yoast_wpseo_focuskw`,
`_yoast_wpseo_focuskeywords`, `_yoast_wpseo_primary_product_brand`; daarnaast `_manufacturer_url`.

## Lessen voor de nieuwe opzet

1. **Niets direct live.** De oude stroom overschreef naam, sku, omschrijving en afbeeldingen meteen in
   de shop. Nieuw: verrijking is een concept in de backoffice; publiceren na goedkeuring (of per regel
   automatisch als het vertrouwen er is).
2. **Sku niet overschrijven** met de BrandPartCode van Icecat. De sku in Woo is onze sleutel naast de EAN.
3. **EAN niet uit "het eerste attribuut" halen**, maar uit het product in de backoffice.
4. **Geen vaste posities** in Icecat-data (gewicht kwam uit `FeaturesGroups[1].Features[1]`); altijd op
   kenmerknaam zoeken, zoals bij de attributen al gebeurde.
5. **Elke stap een eigen, herhaalbare stap** met status: Icecat, attributen, fabrikant-URL, AI-tekst,
   afbeeldingen. Mislukte afbeeldingen zijn een taak, geen stille terugval.
6. **Geen sleutels in URL's of code.** API-sleutels (SerpAPI, OpenAI) staan versleuteld in de instellingen.
7. **Tweede bron naast Open Icecat**: ALSO levert dagelijks `ICEcat-productsheets.xml.zip` (zie
   [LEVERANCIERS.md](LEVERANCIERS.md)); mogelijk met merken die Open Icecat niet heeft.
8. **Attributenmapping beheren in een scherm** in plaats van in code, zodat een nieuw kenmerk geen
   aanpassing van de software vraagt.

## Stand van de nieuwe opzet

**4a — Productinhoud** (klaar): zie [WEBSHOP.md](WEBSHOP.md#productinhoud-fase-4).

**4b — Icecat** (klaar, op Open Icecat):
- De sheet wordt per EAN opgehaald via de Live API, met het account en de taal uit Systeem →
  Instellingen. De hele sheet wordt bewaard, net als "niet gevonden". Na 30 dagen of op verzoek
  wordt hij opnieuw opgevraagd.
- **Verrijken met Icecat** op het productscherm. Je kiest welke delen (naam en teksten,
  afbeeldingen, specificaties) en of bestaande inhoud overschreven mag worden. Standaard worden
  alleen lege velden gevuld en ontbrekende specificaties toegevoegd. Het resultaat is altijd een
  concept.
- Een nieuw product (via "Toevoegen aan webshop") wordt meteen verrijkt. Daarbij vervangt de
  Icecat-titel de omschrijving van de leverancier.
- De attributenmapping staat in Webshop → Attributenmapping, beginnend met de tabel hierboven.
  Het productscherm toont onder "Icecat" alle kenmerken, met de namen die je in de mapping
  gebruikt.
- Nog te doen: `ICEcat-productsheets.xml.zip` van ALSO als tweede bron. Daarvoor eerst een
  voorbeeldbestand bekijken.

**4c — AI-teksten** (klaar):
- **Instellen.** Onder Systeem → Instellingen kies je Claude (Anthropic) of OpenAI, met een eigen
  API-sleutel en optioneel een ander model. Standaard is dat `claude-sonnet-5-5` of `gpt-5.1`.
  Sleutels worden versleuteld opgeslagen, nooit naar de browser gestuurd en nooit in de
  wijzigingshistorie gezet. Een veld met "extra instructies" wordt aan de vaste prompt toegevoegd.
- **Prompt.** Gebaseerd op die uit n8n: alleen aangeleverde gegevens, neutraal Nederlands. De
  uitvoer is JSON met `html_description`, `short_description`, `focus_keyphrase`, `seo_title`
  (≤ 60 tekens) en `seo_description` (≤ 155 tekens).
- **Invoer.** Naam, merk, artikelnummer, webshopcategorie, de Icecat-omschrijving, bulletpoints en
  fabrikant-URL, en de specificaties. Zonder Icecat herschrijft de AI de huidige omschrijving.
- **Teksten schrijven met AI.** Deze knop staat op het productscherm. Je kiest welke delen. Het
  resultaat is een concept, en de oude tekst blijft in de wijzigingshistorie. De HTML wordt
  opgeschoond: alleen h2, h3, p, ul, li, strong en http(s)-links.
- **Nieuw product.** Na "Toevoegen aan webshop" volgt eerst Icecat en daarna de AI, als die is
  ingesteld.
- **Fabrikantpagina als extra bron**, aan strikte regels gebonden:
    1. Alleen voor merken waarvan onder Leveranciers → Merkafspraken een website is ingesteld,
       bijvoorbeeld Sony → `pro.sony`.
    2. Zoeken gaat via Google (SerpAPI) binnen die website: `"<SKU>" site:<domein>`.
    3. Een resultaat telt alleen als het op dat domein staat (https) en als het modelnummer op
       de pagina staat. Daarbij tellen spaties, streepjes en hoofdletters niet mee.
    4. De tekst van de pagina (tot 6.000 tekens, zonder scripts en menu's) gaat mee naar de AI,
       met de opdracht alleen feiten over dit model te gebruiken. De link komt onder de
       omschrijving.
    5. Elke 30 dagen wordt opnieuw gezocht. In de run staat welke pagina's zijn overgeslagen en
       waarom.

**Inhoudscontrole** (Webshop → Inhoudscontrole). De controle draait elke nacht om 03:15 en is ook
met de hand te starten. Ze werkt met vaste regels, zonder AI, en verandert zelf niets.
- **Hoog:** een link naar een andere site dan de shop of een fabrikantwebsite uit Merkafspraken,
  of een restant van AI of een sjabloon ("als AI", "{{", "lorem ipsum", "N/A").
- **Middel:** een ander merk dat de shop verkoopt wordt genoemd in de tekst. Bij beugels is dat vaak
  terecht; die bevinding kun je negeren. Ook dezelfde omschrijving bij meer dan één product valt hieronder.
- **Laag:** een SEO-veld dat leeg of te lang is, of een focus keyphrase die niet in de SEO-titel staat.

Een genegeerde bevinding blijft genegeerd zolang de tekst niet verandert. Een bevinding die is
opgelost, verdwijnt bij de volgende controle. Vanuit de lijst kun je de producten laten herschrijven
door de AI (als concept). Daarna publiceer je ze in één keer via Producten → selectie → Publiceren.

**4d — Slim verrijken** (klaar). Alleen voorstellen, met de reden erbij; jij beslist.
- **Montage-advies** (productscherm → tabel "Montage-advies"). Een beugel, standaard of trolley in
  de backoffice wordt voorgesteld bij een scherm als die op drie punten past:
    1. het VESA-patroon van het scherm staat in de lijst van de beugel of ligt tussen het minimum en
       maximum ervan;
    2. het gewicht van het scherm (zonder voet; anders het gewicht van de distributeur) is niet
       hoger dan de maximale belasting;
    3. de beelddiagonaal valt binnen het schermbereik van de beugel, als die er een opgeeft.

  Een beugel zonder VESA-gegevens of maximale belasting wordt nooit voorgesteld. Er komen
  hoogstens 8 voorstellen per scherm, beste eerst. Een geaccepteerde beugel wordt bij het
  publiceren een upsell in de shop. Een afgewezen beugel komt niet terug.
- **Geschikt voor** (digital signage, digitaal schoolbord, vergaderruimte, presentatie), afgeleid
  met vaste regels uit specificaties en categorie, bijvoorbeeld: 24/7, ≥ 450 cd/m², OPS-slot,
  touch ≥ 65", Google EDLA, Teams/Zoom, projector. Met **"Geschikt voor" bevestigen** wordt een
  bevestigde toepassing het attribuut "Geschikt voor" (na publiceren). Afgewezen voorstellen
  komen niet terug.
- **Bronnen.** De specificaties van het product, de Icecat-kenmerken en het gewicht van de
  distributeur.
- **Wanneer.** Elke nacht om 03:30 voor alle producten, of op het productscherm met de knop
  "Montage-advies en 'Geschikt voor'".
