=== Makkelijkpresenteren Backoffice Bridge ===
Requires Plugins: woocommerce
Stable tag: 1.5.0

1. Opent de Yoast SEO-velden van producten voor de backoffice via de WooCommerce REST API (veld "mp_seo").
2. Toont de beschikbaarheid uit de backoffice op de productpagina, onder de prijs.

Installeren: Plugins > Nieuwe plugin > Plugin uploaden > dit zip-bestand > Activeren
(bij een update: "Vervang huidige met geüploade versie").

Beschikbaarheid aanzetten: WooCommerce > Instellingen > Producten > Voorraad >
"Beschikbaarheid uit de backoffice". Staat de tekst niet op de goede plek in een eigen thema,
gebruik dan de shortcode [mp_beschikbaarheid] in het productsjabloon.

Controle Yoast: in de backoffice onder Systeem > Webshop op "Verbinding testen" klikken.

3. Gearchiveerde producten (vanuit de backoffice) sturen met een 301 door naar de opvolger of de categorie.

4. Ons advies (1.4.0): het advies uit de backoffice als eigen blok, met naam.
Aanzetten: WooCommerce > Instellingen > Producten > Voorraad > "Ons advies tonen": onder de
productsamenvatting of als tabblad. Of de shortcode [mp_advies] in het productsjabloon.
Opmaak voor de websitebouwer: section.mp-advice, h2.mp-advice__heading, div.mp-advice__body,
p.mp-advice__author.

5. Offertes (1.5.0): de offertepagina /?mp_offerte=<code> met de knop "Offerte accepteren" (vult de
winkelwagen en past de offertecoupon toe), en de offertemail via de mailer van WooCommerce. Niets in te
stellen. Opmaak: div.mp-quote, table.mp-quote__lines, form.mp-quote__accept.
