<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Text structure per category: which headings a product description has and what goes under them.
 * Linked to shop categories (sub-categories included) and, as a fallback for products without a
 * shop category yet, to words in the Icecat or distributor category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('text_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('category_ids')->nullable();   // WooCommerce category ids
            $table->json('keywords')->nullable();
            $table->text('structure');
            $table->text('instructions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        $always = 'Noem een onderdeel alleen als de gegevens het noemen. Is er voor een kop niets, laat de kop dan weg.';

        $templates = [
            ['Montage', ['beugel', 'steun', 'bevestiging', 'mount', 'monitorarm', 'trolley', 'standaard', 'statief', 'vloerstandaard', 'plafond'], <<<'TXT'
                <h2>Productbeschrijving</h2> 2 tot 3 zinnen: wat voor bevestiging het is (wand, plafond, vloer, verrijdbaar, bureau) en voor welke schermen.
                <h3>Geschikt voor</h3> een <ul> met de schermgroottes in inch, de VESA-patronen en de maximale belasting in kg.
                <h3>Belangrijkste kenmerken</h3> een <ul> van 3 tot 5 punten: verstelmogelijkheden (kantelen, draaien, hoogte), afstand tot de muur, kabelmanagement, materiaal.
                <h3>Technische toelichting</h3> 1 alinea over montage en bijzonderheden.
                TXT],
            ['Projectoren', ['projector', 'beamer'], <<<'TXT'
                <h2>Productbeschrijving</h2> 2 tot 4 zinnen: lichtbron, lichtopbrengst in ANSI-lumen en resolutie.
                <h3>Belangrijkste kenmerken</h3> een <ul> van 3 tot 6 punten: lichtbron en levensduur, contrast, aansluitingen, geluidsniveau, draadloos presenteren.
                <h3>Plaatsing en projectie</h3> projectieverhouding (throw ratio), beeldgrootte, zoom, lens shift, korte of ultrakorte afstand.
                <h3>Technische toelichting</h3> 1 of 2 alinea's.
                TXT],
            ['Videoconferencing', ['videoconferen', 'conference', 'conferentie', 'webcam', 'speakerphone', 'soundbar', 'collaboration'], <<<'TXT'
                <h2>Productbeschrijving</h2> 2 tot 4 zinnen: wat het is (camera, videobar, speakerphone, systeem) en hoe het wordt aangesloten.
                <h3>Belangrijkste kenmerken</h3> een <ul> van 3 tot 6 punten: camera (resolutie, kijkhoek, zoom, automatisch kadreren), audio (microfoons, bereik, ruisonderdrukking), bediening.
                <h3>Werkt met</h3> platforms en certificeringen (zoals Microsoft Teams, Zoom) en de aansluiting (USB, BYOD, HDMI). Noem alleen wat in de gegevens staat.
                <h3>Technische toelichting</h3> 1 of 2 alinea's.
                TXT],
            ['Displays', ['beeldscherm', 'display', 'signage', 'monitor', 'touch', 'interactief', 'videowall'], <<<'TXT'
                <h2>Productbeschrijving</h2> 2 tot 4 zinnen: schermdiagonaal, resolutie en soort scherm (signage, interactief, videowall).
                <h3>Belangrijkste kenmerken</h3> een <ul> van 3 tot 6 punten: helderheid in cd/m², gebruiksduur (zoals 24/7), ingebouwde mediaspeler of besturingssysteem, touch, aansluitingen.
                <h3>Installatie en montage</h3> VESA-maat, gewicht, portret of landschap, diepte.
                <h3>Technische toelichting</h3> 1 of 2 alinea's.
                TXT],
        ];

        foreach ($templates as $i => [$name, $keywords, $structure]) {
            DB::table('text_templates')->insert([
                'name' => $name,
                'keywords' => json_encode($keywords),
                'category_ids' => json_encode([]),
                'structure' => trim(preg_replace('/^ +/m', '', $structure)),
                'instructions' => $always,
                'is_active' => true,
                'sort' => $i + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('text_templates');
    }
};
