<?php

namespace Tests\Feature;

use App\Models\JobRun;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Suppliers\StockAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Audiobizz XML price list behind a link with a key. Fictional articles. */
class AudiobizzFeedTest extends TestCase
{
    use RefreshDatabase;

    private const XML = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<audiobizz><Artikel><Artikelnr>VB01000</Artikelnr><Omschrijving>Voorbeeld - speaker - 6.5 inch &amp; wit</Omschrijving><Verkoopadvies>250.00</Verkoopadvies><Nettoprijs>200.00</Nettoprijs><Extrakorting>10.00</Extrakorting><Inkoopprijs>180.00</Inkoopprijs><Artikelgroep>Voorbeeld</Artikelgroep><Merk>Voorbeeld</Merk><VerkoopAantal>1</VerkoopAantal><VerkoopEenheid>stuks</VerkoopEenheid><InhoudAantal>1</InhoudAantal><InhoudVoorraadEenheid>stuks</InhoudVoorraadEenheid><Voorraad>7</Voorraad><EANofBarcode>4900000000011</EANofBarcode><Verwacht>11/12/2026</Verwacht><EOL>0</EOL><OpIsOp>0</OpIsOp><Fabrikantcode>VB-65W</Fabrikantcode><Omschrijving_zonder_merk>speaker</Omschrijving_zonder_merk><HScode/></Artikel><Artikel><Artikelnr>VB02000</Artikelnr><Omschrijving>Kabel</Omschrijving><Verkoopadvies/><Nettoprijs>12.00</Nettoprijs><Extrakorting>0</Extrakorting><Inkoopprijs>12.00</Inkoopprijs><Artikelgroep/><Merk>Stock Clearance</Merk><VerkoopAantal>1</VerkoopAantal><VerkoopEenheid>stuks</VerkoopEenheid><InhoudAantal>1</InhoudAantal><InhoudVoorraadEenheid>stuks</InhoudVoorraadEenheid><Voorraad>0</Voorraad><EANofBarcode>VDT05900</EANofBarcode><Verwacht>31/12/2099</Verwacht><EOL>0</EOL><OpIsOp>1</OpIsOp><Fabrikantcode>VDT05900</Fabrikantcode><Omschrijving_zonder_merk>Kabel</Omschrijving_zonder_merk><HScode/></Artikel><Artikel><Artikelnr>VB03000</Artikelnr><Omschrijving>Adapter</Omschrijving><Verkoopadvies/><Nettoprijs>65.00</Nettoprijs><Extrakorting>0</Extrakorting><Inkoopprijs>65.00</Inkoopprijs><Artikelgroep/><Merk>Stock Clearance</Merk><VerkoopAantal>1</VerkoopAantal><VerkoopEenheid>stuks</VerkoopEenheid><InhoudAantal>1</InhoudAantal><InhoudVoorraadEenheid>stuks</InhoudVoorraadEenheid><Voorraad>0</Voorraad><EANofBarcode>VDT05901</EANofBarcode><Verwacht>31/12/2099</Verwacht><EOL>0</EOL><OpIsOp>0</OpIsOp><Fabrikantcode>VDT05901</Fabrikantcode><Omschrijving_zonder_merk>Adapter</Omschrijving_zonder_merk><HScode/></Artikel></audiobizz>
XML;

    private function supplier(): Supplier
    {
        $supplier = Supplier::where('code', 'audiobizz')->sole();
        $supplier->update(['password' => 'https://prijslijst.example.test/export.php?key=geheim', 'is_active' => true]);

        return $supplier;
    }

    public function test_reads_the_xml_price_list_from_the_link(): void
    {
        Http::fake(['prijslijst.example.test/*' => Http::response(self::XML)]);
        $supplier = $this->supplier();

        $summary = JobRun::track('import.audiobizz.full', 'Audiobizz', fn (JobRun $run) => $supplier->feed()->import('full', $run));
        $this->assertNotEmpty($summary);

        $speaker = SupplierItem::where('supplier_id', $supplier->id)->where('sku', 'VB01000')->sole();
        $this->assertSame('4900000000011', $speaker->ean);
        $this->assertSame('VB-65W', $speaker->mpn);
        $this->assertSame('Voorbeeld - speaker - 6.5 inch & wit', $speaker->description);
        $this->assertEquals(180, $speaker->net_price, 'what we pay: Nettoprijs minus Extrakorting');
        $this->assertEquals(250, $speaker->msrp);

        $cable = SupplierItem::where('supplier_id', $supplier->id)->where('sku', 'VB03000')->sole();
        $this->assertNull($cable->ean, 'an article code in the EAN field is not an EAN');
        $this->assertNull($cable->brand, '"Stock Clearance" is not a brand');

        // "Op = op" is not wanted in the backoffice at all.
        $this->assertFalse(SupplierItem::where('sku', 'VB02000')->exists());
        $this->assertFalse($supplier->stock()->where('sku', 'VB02000')->exists());

        $this->assertSame('2026-12-11', $supplier->stock()->where('sku', 'VB01000')->sole()->next_date->toDateString());
        $this->assertNull($supplier->stock()->where('sku', 'VB03000')->value('next_date'));

        // Monthly snapshot: shown, but never counts for availability on the site.
        $availability = app(StockAvailability::class)->forEans(['4900000000011'])->get('4900000000011');
        $this->assertSame('unknown', $availability['status']);
        $this->assertSame('snapshot', $availability['suppliers'][0]['reason']);
        $this->assertSame(7, $availability['suppliers'][0]['quantity']);
    }

    public function test_a_wrong_key_gives_a_clear_message(): void
    {
        Http::fake(['prijslijst.example.test/*' => Http::response('Ongeldige sleutel')]);
        $supplier = $this->supplier();

        $this->expectExceptionMessage('Audiobizz stuurde geen prijslijst terug');
        JobRun::track('import.audiobizz.full', 'Audiobizz', fn (JobRun $run) => $supplier->feed()->import('full', $run));
    }
}
