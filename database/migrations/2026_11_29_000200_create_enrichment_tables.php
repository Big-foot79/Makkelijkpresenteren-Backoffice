<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 4b: settings, Icecat product sheets and the Icecat -> WooCommerce attribute mapping. */
return new class extends Migration
{
    public function up(): void
    {
        // Backoffice settings that administrators change on screen (secrets are stored encrypted).
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->timestamps();
        });

        // One Icecat product sheet per EAN, kept whole so a new mapping can be applied without fetching again.
        Schema::create('icecat_sheets', function (Blueprint $table) {
            $table->id();
            $table->string('ean', 14)->unique();
            $table->string('source', 20)->default('live');   // live (Open Icecat), also (ALSO's sheets)
            $table->string('status', 20);                     // ok, not_found, error
            $table->string('message')->nullable();
            $table->string('title')->nullable();
            $table->string('brand', 100)->nullable();
            $table->string('category')->nullable();
            $table->longText('data')->nullable();             // the sheet as Icecat returns it (JSON)
            $table->timestamp('fetched_at');
            $table->timestamps();
        });

        Schema::create('attribute_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('attribute');                      // name in WooCommerce, e.g. "Resolutie"
            $table->json('features');                         // Icecat feature names, first filled one wins
            $table->boolean('combine')->default(false);       // all filled ones: "name: value | name: value"
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // The mapping of the n8n workflow (docs/VERRIJKING.md), as a starting point.
        $mapping = [
            ['Resolutie', ['Resolutie', 'Projector native resolution']],
            ['Aspect Ratio', ['Oorspronkelijke beeldverhouding']],
            ['Helderheid', ['Helderheid', 'Projector helderheid']],
            ['Beelddiagonaal', ['Beeldschermdiagonaal']],
            ['HD type', ['HD type']],
            ['Display technologie', ['Display technologie']],
            ['Beeldscherm vorm', ['Beeldscherm vorm']],
            ['Kijkhoek', ['Kijkhoek, horizontaal', 'Kijkhoek, verticaal'], true],
            ['VESA maat', ['Paneelmontage-interface']],
            ['Projectietechnologie', ['Projectietechnologie']],
            ['Throw ratio', ['Throw ratio']],
            ['Keystone', ['Keystone correctie, horizontaal', 'Keystone correctie, verticaal'], true],
            ['Type lichtbron', ['Type lichtbron']],
            ['Levensduur lichtbron', ['Levensduur van de lichtbron']],
            ['Levensduur lichtbron (eco)', ['Levensduur van de lichtbron (besparingsmodus)']],
            ['Projectie-afstand', ['Projectie-afstand objectief', 'Projectie afstand (breed)', 'Projectie afstand (tele)'], true],
            ['Stroomverbruik (typisch)', ['Stroomverbruik (typisch)']],
            ['Stroomverbruik (standby)', ['Stroomverbruik (in standby)']],
            ['Energielabel', ['Energie-efficiëntieklasse (SDR)']],
            ['Netwerk', ['Ethernet LAN', 'Wifi', 'Wi-Fi-standaarden'], true],
            ['Kleur', ['Kleur van het product']],
            ['Breedte', ['Breedte ( zonder voet )', 'Breedte apparaat (met standaard)', 'Breedte']],
            ['Hoogte', ['Hoogte (zonder voet )', 'Hoogte apparaat (met standaard)', 'Hoogte']],
            ['Diepte', ['Diepte ( zonder voet )', 'Diepte apparaat (met standaard)', 'Diepte']],
            ['Gewicht', ['Gewicht (zonder voet)', 'Gewicht (met standaard)', 'Gewicht']],
            ['Audio', ['Aantal luidsprekers', 'Aantal ingebouwde luidsprekers', 'Gemiddeld vermogen', 'Audio-uitgangskanalen', 'Ingebouwde audio decoders', 'Geluidsmodi', 'eARC', 'ARC'], true],
        ];

        foreach ($mapping as $i => $row) {
            DB::table('attribute_mappings')->insert([
                'attribute' => $row[0],
                'features' => json_encode($row[1]),
                'combine' => $row[2] ?? false,
                'sort' => $i + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('settings')->insert([
            ['key' => 'icecat.username', 'value' => 'provisionav', 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'icecat.language', 'value' => 'NL', 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('attribute_mappings');
        Schema::dropIfExists('icecat_sheets');
        Schema::dropIfExists('settings');
    }
};
