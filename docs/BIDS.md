# Bids en de mailbox (fase 5)

## Plan

| Stap | Wat |
|---|---|
| **5a** | Mailbox: een gedeelde Microsoft 365-mailbox, elke 10 minuten gelezen. Werk → **Postvak**. Herkent bids/quotes en assortimentslijsten aan afzender en onderwerp. |
| **5b** ✓ | Bids inlezen (de bid staat als tekst in de mail, bij ALSO en TD Synnex gelijk): de Sales Quote van ALSO (en TD Synnex) uitlezen tot een bid: quotenummer, eindklant, artikel, minimumaantal, stukprijs, geldig tot, voorwaarden. |
| **5c** ✓ | Bids in de inkoop: een geldige bid telt mee in de verwachte inkoop en marge, voor die klant; hergebruik bij een volgende order. |
| **5d** ✓ | Bidaanvraag vanuit een webshoporder: een concept-mail aan de fabrikant (iiyama) op naam van de klant, met de voorkeursleverancier (ALSO, of TD Synnex als ALSO geen voorraad heeft). |
| **5e** ✓ | Kick-back: per bid wat er geclaimd kan worden (distributieprijs min bidprijs maal aantal), een maandoverzicht om te claimen. |
| **5f** ✓ | Assortimentsmails: bijlagen van fabrikanten automatisch als assortimentslijst inlezen (zie fase 4e). |
| **5g** ✓ | Offertes met extra korting via een WooCommerce-coupon voor deze klant en deze producten. |

## Mailbox instellen (Microsoft 365)

De backoffice leest met een eigen app-registratie, alleen de ene mailbox en alleen lezen. Hij
verandert niets in de mailbox: berichten blijven ongelezen en op hun plek.

1. **Gedeelde mailbox.** Exchange-beheercentrum → Postvakken → Gedeeld postvak toevoegen, bijvoorbeeld
   `bids@pro-vision.nl`. Een gedeelde mailbox heeft geen licentie nodig. Laat leveranciers
   bidmails hierheen sturen, of stuur ze door met een regel in je eigen mailbox.
2. **App-registratie.** Entra-beheercentrum → App-registraties → Nieuwe registratie,
   "Makkelijkpresenteren Backoffice", alleen deze organisatie, geen omleidings-URI.
   - **Geen** API-machtiging Mail.Read in Entra toevoegen: die geldt voor álle mailboxen. De
     toegang komt in stap 4, beperkt tot één mailbox.
   - Certificaten en geheimen → Nieuw clientgeheim (24 maanden). Kopieer de **waarde**.
   - Noteer de toepassings-id (client) en de directory-id (tenant), plus onder Bedrijfstoepassingen
     de **object-id** van deze app.
3. **Backoffice.** Systeem → Instellingen → Mailbox (Microsoft 365): mailbox, tenant, client en
   geheim invullen, opslaan.
4. **Toegang tot alleen deze mailbox** (Exchange Online PowerShell, als beheerder):

   ```powershell
   Connect-ExchangeOnline
   New-ServicePrincipal -AppId <toepassings-id> -ObjectId <object-id bedrijfstoepassing> -DisplayName "Makkelijkpresenteren Backoffice"
   New-ManagementScope -Name "Backoffice mailbox" -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'bids@pro-vision.nl'"
   New-ManagementRoleAssignment -App <toepassings-id> -Role "Application Mail.Read" -CustomResourceScope "Backoffice mailbox"
   # Controle: InScope moet True zijn voor de bidmailbox en False voor een andere.
   Test-ServicePrincipalAuthorization -Identity <toepassings-id> -Resource bids@pro-vision.nl
   ```

   Voor het versturen van bidaanvragen (5d) komt er één rol bij, ook alleen voor deze mailbox:

   ```powershell
   New-ManagementRoleAssignment -App <toepassings-id> -Role "Application Mail.Send" -CustomResourceScope "Backoffice mailbox"
   ```

   Het kan een half uur tot twee uur duren voor de rechten werken.
5. **Testen.** Werk → Postvak → **Verbinding testen**, daarna **Nu ophalen**. De eerste keer haalt
   de backoffice de berichten van de afgelopen 14 dagen op.

Het clientgeheim staat versleuteld in de backoffice en verloopt na de gekozen termijn. Maak dan een
nieuw geheim en vul het opnieuw in; de foutmelding (401) zegt dat ook.

## Postvak

Werk → Postvak toont alle berichten met hun soort: **Bid / quote**, **Assortimentslijst** of
**Overig**. Bijlagen worden opgeslagen in de backoffice (niet in de mailbox) en zijn alleen voor
beheerders te downloaden, altijd als download en nooit geopend in de browser. Bijlagen boven 25 MB
worden genoemd, maar niet opgeslagen. Wat niet relevant is, kun je **negeren**.

## Bids (5c)

Leveranciers → **Bids**. Een bid hoort bij één eindklant: quotenummer, leverancier (ALSO of TD
Synnex), fabrikant, geldig tot, "in één keer afnemen", voorwaarden, en per artikel het
minimumaantal en de bidprijs exclusief btw. Invoeren kan met de hand; straks vult de mailbox ze (5b).

- **Koppelen.** Een artikel koppelt zichzelf aan het product, op EAN of op het artikelnummer van de
  fabrikant (= SKU).
- **Kick-back.** Bij het opslaan onthoudt de bid de normale prijs bij die leverancier. Het verschil
  met de bidprijs is de kick-back per stuk (overzicht in 5e).
- **Verlopen.** Elke nacht om 00:10 worden bids na hun datum "Verlopen".
- **Op het productscherm** staan de geldige bids met eindklant, prijs, minimumaantal en de marge op
  de webshopprijs. Een bid telt niet mee in de verwachte inkoop: hij geldt alleen voor die klant.
- **Hergebruik.** Komt er een webshoporder binnen van een klant met een geldige bid voor dat product,
  dan ontstaat er een taak: welke bid, bij wie bestellen, en een waarschuwing als het aantal onder
  het minimum ligt. De klant wordt herkend op bedrijfsnaam, zonder rechtsvorm ("B.V.") en
  hoofdletters. Korte namen moeten precies gelijk zijn.

## Bidaanvragen (5d)

Voor iiyama wordt elke order een bidaanvraag (besluit van 3 december 2026). Het werkt voor elk merk
waarbij onder **Merkafspraken** "Bidprijzen per mail" staat. Daar stel je ook in:
- **Aanvragen naar** (en eventueel cc): de contactpersoon bij de fabrikant.
- **Vanaf aantal stuks**: leeg betekent elke order.
- **Voorkeursleveranciers** in volgorde, standaard ALSO en dan TD Synnex.

**De route.**
1. Een webshoporder wordt betaald (status "In behandeling"), of staat "In de wacht" bij betaling op
   rekening. Daarvoor is in WooCommerce de webhook **Bestelling bijgewerkt** nodig, met dezelfde
   bezorg-URL als de andere webhooks.
2. Zijn er regels van zo'n merk zonder geldige bid voor deze klant, dan zet de backoffice een
   aanvraag klaar. Daarin staan de eindklant (bedrijfsnaam), artikelen met artikelnummer en EAN,
   aantallen en de ordernummer als referentie. Ook de voorkeursleverancier staat erin: de eerste die
   alle regels op voorraad heeft (ALSO, anders TD Synnex), of anders de eerste keuze.
3. Er komt een taak **"Bid aanvragen bij iiyama voor order …"**, en de aanvraag staat onder
   Leveranciers → **Bidaanvragen**. Met **Bidaanvraag versturen** lees je de mail na, pas je hem aan
   en verstuur je hem vanuit de gedeelde mailbox (kopie in Verzonden items). Of kies **Niet aanvragen**.
4. Wordt de order geannuleerd, terugbetaald of mislukt, dan vervalt een klaargezette aanvraag. Was hij
   al verstuurd, dan komt er een taak om hem in te trekken.

Er gaat nooit een mail weg zonder dat iemand op Versturen klikt. De ondertekening stel je in onder
Instellingen → Mailbox. Zorg dat de bevestigingen van ALSO en TD Synnex in de gedeelde mailbox
binnenkomen (adres bij de leverancier of een doorstuurregel); daar leest 5b ze straks uit.

## Bids uitlezen (5b)

ALSO en TD Synnex sturen de bid als **Sales Quote** in de tekst van de mail, in dezelfde opbouw. De
backoffice herkent zo'n mail aan de regel "Sales Quote QT…", dus ook als je hem doorstuurt. Uit de mail
komen:

| In de mail | In de bid |
|---|---|
| Sales Quote **QT…** ALSO Nederland B.V. / TD SYNNEX … | quotenummer en leverancier |
| End-User: naam, plaats | eindklant (plaats in de notitie) |
| No. · (Description) · Quantity · Unit Price Excl. VAT · Valid until | per artikel: artikelnummer, minimumaantal, bidprijs, geldig tot |
| "Afname in één keer …", "minimale aantallen", kick-back | voorwaarden en "in één keer afnemen" |

Het artikel koppelt zichzelf aan het product op het artikelnummer (= SKU). Is er een verstuurde (of nog
klaargezette) bidaanvraag voor dezelfde eindklant en hetzelfde product, dan wordt die "Bid ontvangen". Er
komt een taak **"Bid QT… ontvangen: order … bestellen bij ALSO"**. Dezelfde quote nog een keer
(opnieuw gestuurd of twee keer doorgestuurd) werkt de bid bij, maar maakt geen tweede aan.

Mail die binnenkwam voordat de lezer bestond, of die niet vanzelf herkend werd: Postvak → **Bid uitlezen**.
Lukt het uitlezen niet, dan zegt de notitie bij het bericht dat, en voer je de bid met de hand in.

## Kick-back (5e)

Hoe ALSO en TD Synnex de maandelijkse claim willen ontvangen, is nog niet bekend. Daarom is er een
algemene Excel met alles wat voor een claim nodig is. Willen ze een vast formaat, dan wordt de export
daarop aangepast.

1. **Besteld vastleggen.** Op de taak "Bid … ontvangen", of op de bid zelf: **Besteld**, met de datum en
   per artikel het aantal. De bid gaat naar "Besteld" en de taak is klaar.
2. **Overzicht.** Leveranciers → **Kick-back** toont alle bestelde bidregels die nog niet geclaimd zijn,
   met de distributieprijs (de normale prijs bij die leverancier toen de bid binnenkwam), de bidprijs
   en de kick-back per stuk en totaal. Bovenaan staat het openstaande bedrag per leverancier.
3. **Claimen.** Filter op leverancier en maand, selecteer alles en kies **Excel downloaden**. Kolommen:
   leverancier, quotenummer, eindklant, onze order, besteld op, fabrikant, artikelnummer, EAN,
   omschrijving, aantal, distributieprijs, bidprijs, kick-back per stuk en totaal.
4. **Markeren.** Na het versturen: **Als geclaimd markeren**, met een referentie. Zo wordt niets dubbel
   of vergeten geclaimd.

Ontbreekt de distributieprijs (het artikel stond niet in de lijst van die leverancier), dan vul je die
in bij de bid; het overzicht waarschuwt ervoor.

## Offertes (5g)

Offertes worden in de backoffice gemaakt (besluit van 4 december 2026), onder Webshop → **Offertes**. Voor
offertes slaat de backoffice de contactnaam en het e-mailadres op; elders nog steeds niet.

- **Maken.** Bedrijf, contactpersoon, e-mail, geldig tot (standaard 14 dagen) en een bericht. Per product het
  aantal en de offerteprijs, exclusief btw zoals in de shop. Onder elke regel staan de shopprijs, de inkoop
  (een geldige bid voor deze klant, anders de verwachte inkoop) en de marge. Onder de minimummarge
  (Instellingen → Offertes, standaard 10%) kleurt die rood; het blokkeert niets.
- **Versturen.** De backoffice maakt in WooCommerce één coupon aan:
  - korting = shopprijs min offerteprijs, voor alle regels samen;
  - alleen voor deze producten en dit e-mailadres;
  - één keer te gebruiken, alleen met (ongeveer) alles uit de offerte in de winkelwagen;
  - verloopt op de geldigheidsdatum.

  De klant krijgt de offertemail **van de webshop zelf** (mailer van WooCommerce, via de brug-plugin 1.5.0),
  met een link naar de offertepagina in de shop.
- **Accepteren.** Op de offertepagina zet **Offerte accepteren** de producten in de winkelwagen, met de coupon.
  De klant rekent af zoals altijd. De bestelling komt binnen als elke andere; iiyama-regels krijgen dus ook
  een bidaanvraag. De offerte gaat naar **Besteld**, met het ordernummer.
- **Wijzigen.** Producten toevoegen of weghalen kan altijd. **Bijwerken in de shop** past de coupon en de
  pagina aan; de link blijft gelijk. **Opnieuw versturen** stuurt de mail nog een keer.
- **Intrekken.** De coupon verloopt en de pagina zegt dat de offerte niet meer geldt. Er wordt niets verwijderd.
- **Verlopen.** Elke nacht gaan offertes na hun datum naar "Verlopen".

Er gaat niets naar de shop zolang "Schrijven naar de webshop" uit staat. De offertepagina staat nooit in
zoekmachines (noindex). Wie de link heeft, ziet de offerte; de korting werkt alleen met het e-mailadres van de klant.

## Assortimentslijsten uit de mail (5f)

Een mail in de mailbox met een prijslijst als bijlage (.xlsx, .ods of .csv met "prijslijst", "pricelist",
"assortiment" of "range" in de naam of het onderwerp) wordt vanzelf een **assortimentslijst**, ook als je hem
doorstuurt. Het merk komt uit de bestandsnaam of het onderwerp, als heel woord: "Pricelist_LG_Business_…" is LG.

- **Inlezen.** Alle tabbladen met een EAN- en prijskolom, elk met hun eigen kopregel. Bij LG zijn dat Signage
  en HTV; de led-tabbladen zonder EAN worden overgeslagen. Een kop over twee regels wordt samengevoegd.
  "Managed Acount" is de inkoopprijs, "MSRP" en "End User" zijn de adviesprijs. Per regel worden de
  productgroep (de tussenkopjes, zoals "Basic 4K Displays") en de opmerking (LG: "News") bewaard.
- **De nieuwe lijst vervangt de oude.** De vorige assortimentslijst van hetzelfde merk geldt tot de dag voor
  de nieuwe; alleen de nieuwste prijzen tellen mee in de verwachte inkoop.
- **Een taak** zegt wat het betekent: "Nieuwe assortimentslijst LG: 3 niet meer op de lijst, 2 EOL, 5 nieuw".
  Op de prijslijst staan de knoppen:
  - **Niet meer op de lijst**: voorstellen om uit te faseren.
  - **EOL volgens de fabrikant**: producten in de shop die de fabrikant als EOL markeert ("EOL `26 Jan"),
    voorstellen om uit te faseren. Uitgefaseerd blijft een product bestelbaar zolang er voorraad is.
  - **Nieuw op de lijst**: concepten maken, gevuld met Icecat.
- **Met de hand.** Postvak → **Als assortimentslijst inlezen**, of een lijst uploaden onder Prijslijsten met
  "Alle tabbladen inlezen" aan.
- **Niet gelukt?** Een oud .xls-bestand of een onbekend merk: de notitie bij het bericht zegt wat er moet
  gebeuren. Herkent de import de kolommen niet, dan staat de lijst klaar om ze te kiezen.

### Prijsinformatie in de mailtekst (iiyama)

iiyama stuurt geen bestand, maar een tabel in de mail zelf: een nieuwe prijslijst (model, EAN, marktprijs
incl. en ex. btw, eventueel jullie prijs en een opmerking, en de verwachte inkoop via de distributeur op basis
van een SBO), of prijsverhogingen (model, pijl, straatprijs incl. en ex. btw, opmerking). Zo'n mail wordt
vanzelf herkend (soort **Prijsinformatie**) en een prijslijst:

- Een regel begint bij een modelnummer; de EAN, de prijzen en de opmerking erna horen erbij. Lege cellen
  vallen in de tekst weg, daarom telt de volgorde: de tweede prijs is de straatprijs ex. btw (adviesprijs),
  en bij een prijslijst met "verwachte inkoop" is de laatste prijs de inkoop.
- Modellen die iiyama aanraadt **offline te halen** krijgen de opmerking "EOL" en staan onder de knop
  **EOL volgens de fabrikant**. Een kort model ("TE8612MIS") geldt ook voor de varianten ("TE8612MIS-B3AG").
- De datum komt uit het onderwerp of de tekst ("ingaande op 2 november 2026", "16-feb"); anders de dag van
  ontvangst.
- Zo'n mail is een **deel** van het assortiment: er is geen knop "Niet meer op de lijst".
- Kleuren (rood = gewijzigd, paars = nieuw) gaan in de tekst verloren; "nieuw" is wat de backoffice nog niet kent.

**Per merk telt de nieuwste lijst** (op geldigheidsdatum) waarop een product staat. Een prijsverhoging vervangt
dus de oudere prijs, ook als de nieuwe lijst maar een deel van het assortiment noemt; de oude "verwachte
inkoop" telt dan niet meer mee.

Mail die er al stond: Postvak → **Prijsinformatie inlezen**.
