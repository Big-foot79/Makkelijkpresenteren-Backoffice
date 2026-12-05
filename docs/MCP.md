# AI-agents en de MCP-server

De backoffice heeft een eigen MCP-server (via het officiële pakket `laravel/mcp`). Een AI-agent
zoals Claude kan daarmee de backoffice lezen en, in latere fases, taken uitvoeren.

## Uitgangspunten

1. **Eén bron van logica.** Tools roepen dezelfde acties aan als het beheer en de queue.
2. **Een agent is een gebruiker.** Rol *AI-agent*, eigen token, kan niet inloggen in het beheer.
3. **Alles wordt gelogd.** Wijzigingen via MCP staan in de wijzigingshistorie met de agent als actor
   en kanaal `mcp`.
4. **Voorstel vóór uitvoering.** Acties met gevolgen worden een taak *ter goedkeuring*.
5. **Eerst lezen, dan schrijven.** Fase 1 bevat alleen leestools.

## Agent aanmaken

```sh
php artisan backoffice:agent "Claude" claude@agents.local
```

Het token wordt één keer getoond. Opnieuw draaien met hetzelfde e-mailadres geeft een extra token.
Tokens intrekken: in het beheer onder *Systeem → Gebruikers* (agent uitzetten), of
`php artisan tinker` → `User::whereEmail('claude@agents.local')->first()->tokens()->delete()`.

## Claude als connector (OAuth)

Sinds 4 december 2026 kan Claude (claude.ai en de Claude-apps) de backoffice als connector gebruiken. De
koppeling werkt met OAuth (laravel/mcp met Laravel Passport); er is geen token in te vullen.

1. Claude → Instellingen → Connectors → **Aangepaste connector toevoegen**, URL
   `https://<domein van de backoffice>/mcp`. Laat client-id en geheim leeg: Claude registreert zichzelf.
2. Claude opent de backoffice: inloggen (als je dat nog niet was) en daarna **Goedkeuren**.
3. Klaar. De connector werkt alleen voor een **actieve beheerder**; een gewone gebruiker kan wel
   goedkeuren, maar de MCP-server weigert dan (403).

Veiligheid:
- Alleen terugkeeradressen van `https://claude.ai` en `https://claude.com` mogen zich registreren
  (`config/mcp.php`); andere apps kunnen dat niet.
- Alle tools lezen alleen. Wijzigingen gaan via de schermen, met iemands akkoord.
- Toegangstokens gelden een dag; Claude vernieuwt ze met een vernieuwingstoken (30 dagen).
- Intrekken: zet de gebruiker uit (Systeem → Gebruikers), of verwijder de client uit de tabel
  `oauth_clients` (tinker).
- De sleutels staan op het blijvende volume (`storage/app/private/oauth`); de backoffice maakt ze zelf
  aan als ze ontbreken.

Na het toevoegen van Passport: draai bij gelegenheid `composer audit` (vanaf deze omgeving was de lijst met
adviezen niet bereikbaar).

## Verbinden met een agent-token

- URL: `https://<domein>/mcp` (Streamable HTTP)
- Header: `Authorization: Bearer <token>`

Voorbeeld voor een MCP-client die een JSON-configuratie gebruikt:

```json
{
  "mcpServers": {
    "backoffice": {
      "type": "http",
      "url": "https://backoffice.makkelijkpresenteren.nl/mcp",
      "headers": { "Authorization": "Bearer <token>" }
    }
  }
}
```

Lokaal testen met de MCP Inspector:

```sh
php artisan mcp:inspector mcp
```

## Tools

| Tool | Soort | Wat het doet |
|---|---|---|
| `backoffice-status` | Lezen | Overzicht: open taken per soort, runs van de laatste 24 uur, en per leverancier hoe vers voorraad en catalogus zijn |
| `list-open-tasks` | Lezen | Open taken, optioneel gefilterd op soort |
| `list-job-runs` | Lezen | Recente runs, optioneel alleen mislukte of van één type, met samenvatting |
| `search-supplier-items` | Lezen | Leveranciersartikelen zoeken op EAN, artikelnummer, fabrikantnummer, merk of omschrijving; met inkoopprijs, adviesprijs, voorraad per leverancier en de beschikbaarheid zoals op de site |
| `search-products` | Lezen | Webshopproducten zoeken op EAN, SKU, merk of naam; met webshopprijs, laagste inkoop, marge, beschikbaarheid en wat er nu in WooCommerce staat |
| `list-inbound-mails` | Lezen | Berichten in het Postvak, met soort, status en bijlagen |
| `read-inbound-mail` | Lezen | Eén bericht: de tekst, en van een Excel- of csv-bijlage de eerste regels per tabblad |
| `list-price-lists` | Lezen | Prijs- en assortimentslijsten; met `id` ook de regels, te filteren (bijv. op "EOL") |
| `list-bids` | Lezen | Bids per eindklant met regels en kick-back, en de open bidaanvragen |
| `list-quotes` | Lezen | Offertes met regels, shopprijs, offerteprijs en korting (zonder contactgegevens) |
| `list-link-report` | Lezen | Koppelrapport: aantallen per koppelstatus, of de producten met een status (zonder EAN, EAN voorgesteld) met SKU, naam en voorgestelde EAN |
| `list-odoo-report` | Lezen | Odoo-producten en het Odoo-rapport: aantallen per bevinding en per maker, of producten met varianten, barcode, prijzen, koppeling en naamvoorstel |

## Gepland

| Tool | Soort | Fase |
|---|---|---|
| Product zoeken (EAN, naam, merk; prijsopbouw, voorraad per leverancier, concurrentprijs) | Lezen | 3 |
| Marge-overzicht | Lezen | 3 |
| Verrijking opnieuw starten | Uitvoeren | 4 |
| Producttekst herschrijven | Ter goedkeuring | 4 |
| Bid-aanvraag opstellen | Ter goedkeuring | 5 |
| Taak afhandelen (conflict overnemen of terugzetten) | Ter goedkeuring | 3 |
