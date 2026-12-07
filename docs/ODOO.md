# Odoo (fase 7)

De backoffice leest de verkoopbare producten van Pro-Vision uit Odoo, koppelt ze op barcode aan de
backoffice en maakt een rapport van wat opgeruimd moet worden. **Er wordt nog niets naar Odoo
geschreven.** Producten aanmaken en prijzen bijwerken komt later, achter een eigen schakelaar.

## Instellen

1. **Gebruiker in Odoo.** Maak een aparte gebruiker (bijv. "Backoffice") met alleen leesrecht op
   Verkoop en Voorraad. Zo staat in Odoo zichtbaar wat de backoffice doet, en kan hij niets wijzigen.
2. **API-sleutel.** Log in als die gebruiker: Mijn profiel → Accountbeveiliging → Nieuwe API-sleutel.
   Odoo laat sleutels hooguit 3 maanden gelden.
3. **In de backoffice:** Systeem → Instellingen → Odoo: adres (`https://odoo.pro-vision.nl`),
   API-sleutel (wordt versleuteld opgeslagen), de einddatum van de sleutel en het bedrijfs-id
   (Pro-Vision AV BV = 1). De database alleen invullen als de server er meer dan één heeft.
4. **Testen:** Odoo → Odoo-rapport → Verbinding testen, daarna Nu ophalen.

Twee weken voordat de sleutel verloopt komt er een taak om een nieuwe te maken.

De koppeling gebruikt de JSON-2 API van Odoo 19 (`/json/2/<model>/<methode>`); de oude XML-RPC
is sinds Odoo 19 afgeschreven. Zo blijft hij werken bij de overstap naar Odoo 20.

## Wat er gelezen wordt

Elke nacht om 03:45, of met Nu ophalen:

- productsjablonen met "Kan verkocht worden", van Pro-Vision en zonder bedrijf (Mart-Design blijft
  erbuiten): naam, categorie, tags, type, aangemaakt door en wanneer;
- hun varianten: naam, barcode, interne referentie, kostprijs en verkoopprijs.

Een variant wordt gekoppeld aan het backofficeproduct met dezelfde EAN, of met die barcode als
"andere EAN bij een distributeur". Op het productscherm staat dan "In Odoo". Daarnaast zoekt de
backoffice elke barcode op bij de distributeurs, ook voor assortiment dat niet in de shop staat
(bijv. AUDAC en Sennheiser bij Audiobizz): bij de variant staat dan "Bij: Audiobizz". Wat in Odoo
gearchiveerd wordt, verdwijnt uit de kopie in de backoffice.

## Odoo-rapport

Odoo → Odoo-rapport, tabblad **Op te ruimen**:

| Bevinding | Wanneer |
|---|---|
| Geen categorie | De categorie is leeg. |
| EAN of modelnummer als naam | De naam is één woord, zoals "8721246341086" of "TW1025LASC-B3PNR". |
| Dubbele barcode | Dezelfde barcode staat op meer dan één variant. |

Tabblad **Schrijfwijze**: namen zonder " - " (niet volgens "Merk - Serie/Type - extra -").
Tabblad **Zonder barcode**: goederen (geen diensten) met een variant zonder barcode; vaak terecht,
zoals licenties of kabel op maat. Deze twee tellen niet mee in de taak.

Per product staat wie het aanmaakte en wanneer. Kent de backoffice het product (via de barcode,
bij een distributeur of in de shop), dan staat er een naamvoorstel bij, zoals
"Neomounts - WL40S-950BL18 - Heavy duty wall mount -". Bij een sjabloon met meerdere varianten
(een serie) is er geen voorstel: de serienaam kiest een mens.

Nieuwe bevindingen komen in één taak, "Odoo: N producten op te ruimen (X nieuw)". Aanpassen doe je
voorlopig in Odoo zelf; de nacht erna verdwijnt het uit het rapport. Hernoemen in Odoo is veilig
voor offertes: die verwijzen naar het product, niet naar de naam.

## Naar Odoo (fase 7e)

Los van de shop kies je wat naar Odoo gaat: **Naar Odoo** bij een product (productscherm of
selectie in Producten) of bij een leveranciersartikel (ook Audiobizz). Er komt een voorstel onder
**Odoo → Naar Odoo**:

- **Kostprijs** = de verwachte inkoop (prijslijst, merkkorting of distributeur).
- **Verkoopprijs** = de adviesprijs; zonder adviesprijs kostprijs + 30% (× 1,3).
- **Merk** en **type** komen uit het product of het artikel; de **categorie** wordt voorgesteld
  (waar dit merk in Odoo meestal staat) en controleer je zelf.

Bij **Controleren** kies je:

| Keuze | Wat er in Odoo gebeurt |
|---|---|
| Niets (los product) | Nieuw product "Merk - Type - extra -" met verkoopprijs, barcode en kostprijs. |
| Nieuwe serie | Nieuw product "Merk - Serie - extra -" met prijs 0 en kenmerk Uitvoering = type; de prijs staat op de uitvoering (zoals de Sony BZ35L). Tags voor merk en serie. |
| Bestaande serie | De uitvoering wordt toegevoegd aan dat product in Odoo. |
| (barcode staat al in Odoo) | Alleen kostprijs en verkoopprijs van dat product worden bijgewerkt. |

**Staat het al in Odoo?** De backoffice zoekt op elke EAN van het product (ook die van de
distributeurs), zodat een product niet dubbel wordt aangemaakt. Odoo-producten zonder barcode
("Audac - BASSO118 - (OB)") herkent hij op modelnummer in de naam: dan staat bij
Leveranciersartikelen in de kolom **In Odoo** "mogelijk", en wacht het voorstel op jouw keuze:
het bestaande product bijwerken (dat krijgt dan meteen de barcode, zodat het voortaan herkend wordt)
of **Toch als nieuw product aanmaken**. Staat een product al twee keer in Odoo, dan meldt het
rapport "Product staat dubbel in Odoo" en schrijft Prijzen bijwerken alleen naar het product dat je
in het rapport kiest.

Eerst altijd **Proefrun**: die zegt per product wat er zou gebeuren en schrijft niets. Pas met
**Schrijven naar Odoo** aan (Systeem → Instellingen → Odoo) verschijnt **Naar Odoo schrijven**.

De backoffice verwijdert nooit iets in Odoo, verplaatst geen varianten en weigert een kenmerk toe
te voegen aan een product zonder serie: dan zou Odoo het bestaande product vervangen en verwijzen
offertes naar een gearchiveerd product. Zo'n product maak je eerst in Odoo zelf tot serie.

Voor schrijven heeft de Odoo-gebruiker van de backoffice schrijfrecht op producten nodig
(Voorraad: Beheerder, of Verkoop: Beheerder).

## Tot serie maken

Staat een product dat bij een serie hoort als los product in Odoo (zoals de iiyama TE8615A-B2AG),
kies dan in het Odoo-rapport bij dat product **Tot serie maken**: naam van de serie (voorstel uit het
type, bijv. "iiyama - TE15A-B2AG Series -") en de uitvoering van dit product (TE8615A-B2AG).

Odoo geeft een kenmerk met één waarde aan de bestaande variant, in plaats van een nieuwe te maken:
het product houdt zijn id, barcode, kostprijs en offertes. De verkoopprijs verhuist naar de
uitvoering, de serie krijgt prijs 0 (zoals de Sony BZ35L). De backoffice controleert daarna dat
het product behouden bleef. Andere maten voeg je toe met Naar Odoo → bestaande serie.
Met schrijven uit is het een proefrun.

## Barcodes voorstellen

Bij elke ophaalrun zoekt de backoffice voor Odoo-varianten **zonder barcode** het artikel met
hetzelfde merk en modelnummer bij de distributeurs (ook Audiobizz) en in prijslijsten met EAN's.
Gevonden: tabblad **Barcode voorstel**, met per variant de EAN en waar die vandaan komt. Selecteer
en kies **Barcodes zetten** (met schrijven uit: proefrun).

Voorzichtig gebouwd:
- alleen als er voor dat modelnummer precies één EAN is (gebruiken distributeurs verschillende
  EAN's, dan wint die van de shop, anders geen voorstel);
- nooit een EAN die al op een ander Odoo-product staat; vlak voor het schrijven wordt dat in Odoo
  zelf nog eens gecontroleerd;
- niet als de prijs in Odoo meer dan 35% van de adviesprijs afwijkt (waarschijnlijk een ander product);
- kleuren: Zwart = -BK of /B, Wit = -WH of /W; "Normaal" of "Set" zijn geen modelnummer.

Met een barcode wordt het product daarna gewoon herkend: prijzen, kostprijscontrole en geen dubbele
producten meer via Naar Odoo.

## Producten zonder barcode: herkennen op modelnummer

Veel Q-SYS-producten hebben in Odoo geen barcode. Lees de lijstprijzen in als prijslijst met merk
**Q-SYS** (Inkoop → Prijslijsten, de "Q-SYS LIST PRICE List" van QSC EMEA). Bij elke ophaalrun
herkent de backoffice dan de Odoo-varianten op modelnummer, ook in de korte schrijfwijze van Odoo:

| In Odoo | In de lijst |
|---|---|
| Q-SYS - CX-Q Series Amplifiers - (2K4) | CX-Q 2K4 |
| QSC - AD-P - (P4T, Zwart) | AD-P4T-BK |
| Q-SYS - Performance Serie DC - Yoke Mount - (PL-DC24, Zwart) | PL-DC24-YM-BK |
| QSC - AD-C Series - (C4T-ZB) | AD-C4T-ZB-WH (bestaat alleen in wit) |

Een match telt niet als de prijs in Odoo meer dan 35% van de lijstprijs afwijkt: dan is het
waarschijnlijk een ander product (een beugel in plaats van de luidspreker). QSC en Q-SYS gelden als
hetzelfde merk.

Bij de variant staat dan "Bij: Prijslijst Q-SYS (CX-Q 2K4, lijstprijs € …)". De verwachte
kostprijs is de lijstprijs min de korting van Q-SYS onder **Merkafspraken**; zonder merkafspraak
wordt alleen de lijstprijs getoond. **Prijzen bijwerken** zet kostprijs en verkoopprijs
(lijstprijs) via Naar Odoo, op het product zelf (zonder barcode).

## Series met een ander kenmerk of een serieprijs

Niet elke serie gebruikt "Uitvoering". De LH60 van iiyama gebruikt bijvoorbeeld "size" met waarden
als "32 inch". Voeg je via Naar Odoo een variant toe aan zo'n serie, dan gebruikt de backoffice het
kenmerk van die serie; vul de waarde in zoals bij de andere varianten ("43 inch").

Sommige series hebben een serieprijs (de prijs van het kleinste model) met per variant het verschil.
De backoffice rekent daar gewoon mee: een nieuwe variant krijgt als toeslag zijn prijs min de
serieprijs. Tabblad **Serieprijs** in het Odoo-rapport toont die series; met **Serieprijs naar 0**
(bij het product) zet je ze eenmalig om naar de schrijfwijze van de Sony BZ35L: serie € 0, volle
prijs per variant. Elke variant houdt dezelfde prijs; de backoffice controleert dat na afloop.

## Bijhouden (fase 7e)

Na elke ophaalrun vergelijkt de backoffice, zonder iets in Odoo te veranderen:

- **Kostprijs wijkt af** (tabblad): de kostprijs in Odoo verschilt meer dan 2% (en minstens € 1)
  van de verwachte inkoop: die van het gekoppelde shopproduct, of anders de laagste prijs bij de
  distributeurs voor die barcode (zo komen de maandelijkse wijzigingen van Audiobizz boven). Selecteer
  en kies **Prijzen bijwerken**: er komen voorstellen onder Naar Odoo. De verkoopprijs wordt daar de
  adviesprijs; zonder adviesprijs blijft de huidige prijs in Odoo staan, tenzij die onder
  kostprijs + 30% zit.
- **Met de hand gewijzigd** (tabblad en één taak): wat de backoffice schreef, is daarna in Odoo
  anders gezet. Klopt Odoo, dan doe je niets; anders Prijzen bijwerken.

**Naam toepassen** (selectie in het Odoo-rapport) zet het naamvoorstel als naam in Odoo. Met
schrijven uit is het een proefrun die alleen laat zien welke namen zouden veranderen.
