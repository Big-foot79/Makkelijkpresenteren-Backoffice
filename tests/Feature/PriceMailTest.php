<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\InboundMails\Pages\ListInboundMails;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Inbox\MailFetcher;
use App\Inbox\PriceMailReader;
use App\Models\BrandTerm;
use App\Models\InboundMail;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Task;
use App\Models\User;
use App\Pricing\PurchasePrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5f: price tables in the text of a mail, as iiyama sends them. Layout as in the real mails; amounts changed. */
class PriceMailTest extends TestCase
{
    use RefreshDatabase;

    /** "Wijzigingen n.a.v. nieuwe prijslijst": EAN, street price, our price (sometimes empty), note, expected purchase. */
    private const NEW_LIST = "Hi,\r\n\r\nVandaag is er een nieuwe prijslijst uitgekomen.\r\n\r\nOok zijn er een aantal modellen welke ik aanraad offline te halen. Deze zijn inmiddels (of raken bijna) op bij de distri’s.\r\n\r\n\r\n\r\nTE8612MIS\r\n\r\n TE8613A-B1AG\r\n\r\n\r\n\r\nBij vragen hoor ik graag van je.\r\n\r\n16-feb\r\n\r\nIndicatie Marktprijs\r\n\r\n Indicatie Marktprijs\r\n\r\n Pro-Vision\r\n\r\n Pro-Vision opmerking\r\n\r\n Verwachte inkoop distri\r\n\r\nType\r\n\r\nEAN\r\n\r\nIncl. BTW\r\n\r\n Ex. BTW\r\n\r\n\r\n\r\n\r\n\r\nEx. BTW\r\n\r\nTW3226AS-B3P\r\n\r\n4948570000708\r\n\r\n€           700\r\n\r\n €              579\r\n\r\n\r\n\r\n\r\n\r\n€                       490\r\n\r\nLH5075UHS-B2AG\r\n\r\n4948570000241\r\n\r\n€           800\r\n\r\n €              661\r\n\r\n €                        658\r\n\r\n Komt niet boven bij display - iiyama\r\n\r\n €                       560\r\n\r\nLH9875UHS-B2AG\r\n\r\n4948570000923\r\n\r\n€       3.400\r\n\r\n €           2.810\r\n\r\n €                     2.805\r\n\r\n\r\n\r\n€                   2.390\r\n\r\nTE9218UWI-B1AG\r\n\r\n\r\n\r\n€       2.900\r\n\r\n €           2.397\r\n\r\n €                     2.395\r\n\r\n\r\n\r\n€                   2.110\r\n\r\n\r\n\r\nMet vriendelijke groet,\r\nKind regards,\r\n\r\nAccount Manager | iiyama international\r\nT: +31 (0) 20 000 0000\r\n";

    /** Price increase: no EAN (one in the note), street incl./excl., an arrow and a note. */
    private const INCREASE = "Goedemorgen,\r\n\r\nHelaas moeten wij ook melden dat wij een flink aantal prijzen hebben moeten verhogen. Dit zal vanaf aankomende maandag (2 november) het geval zijn.\r\n\r\nNieuw – Prijsverhoging\r\n\r\nModel\r\n\r\nWijziging\r\n\r\nStreet incl VAT\r\n\r\n Street excl VAT\r\n\r\nOpmerking\r\n\r\nTW3226AS-B3P\r\n\r\n→\r\n\r\n€                699,00\r\n\r\n €                 577,69\r\n\r\n\r\n\r\nLH5075UHS-B2AG\r\n\r\n↑\r\n\r\n€                900,00\r\n\r\n €                 743,80\r\n\r\n\r\n\r\nTW1025LASC-B3PNR\r\n\r\n→\r\n\r\n€                349,00\r\n\r\n €                 288,43\r\n\r\nVanaf 10 stuks op SBO\r\n\r\nLE11566UHSB-B1AG\r\n\r\n→\r\n\r\n€            9.999,00\r\n\r\n €             8.263,64\r\n\r\nEAN 4948570000259\r\n\r\nMet vriendelijke groet,\r\nKind regards,\r\n\r\niiyama Benelux B.V.\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        BrandTerm::create(['brand' => 'iiyama']);
    }

    private function mail(string $text, string $subject): InboundMail
    {
        $mail = InboundMail::create(['graph_id' => uniqid(), 'internet_message_id' => uniqid('<'), 'from_address' => 'martijn@voorbeeld.nl',
            'subject' => $subject, 'received_at' => '2026-12-04 11:10', 'body_text' => $text]);
        $mail->update(['kind' => MailFetcher::classify($mail)]);

        return $mail;
    }

    public function test_parse_the_new_price_list(): void
    {
        $parsed = PriceMailReader::parse(self::NEW_LIST, Carbon::parse('2026-12-04'));

        $this->assertSame(['TE8612MIS', 'TE8613A-B1AG'], $parsed['offline']);
        $this->assertTrue($parsed['has_purchase']);
        $this->assertSame('2026-02-16', $parsed['valid_from']);

        $rows = collect($parsed['rows'])->keyBy('mpn');
        $this->assertSame(['4948570000708', 579.0, 490.0], [$rows['TW3226AS-B3P']['ean'], $rows['TW3226AS-B3P']['msrp'], $rows['TW3226AS-B3P']['purchase_price']]);
        $this->assertSame([661.0, 560.0, 'Komt niet boven bij display - iiyama'], [$rows['LH5075UHS-B2AG']['msrp'], $rows['LH5075UHS-B2AG']['purchase_price'], $rows['LH5075UHS-B2AG']['note']]);
        $this->assertSame([2810.0, 2390.0], [$rows['LH9875UHS-B2AG']['msrp'], $rows['LH9875UHS-B2AG']['purchase_price']]);
        $this->assertNull($rows['TE9218UWI-B1AG']['ean']);
        $this->assertSame(2110.0, $rows['TE9218UWI-B1AG']['purchase_price']);
        $this->assertSame('EOL: advies fabrikant om offline te halen', $rows['TE8612MIS']['note']);
        $this->assertCount(6, $rows);   // no signature lines ("T: +31 …")
    }

    public function test_parse_the_price_increase(): void
    {
        $parsed = PriceMailReader::parse(self::INCREASE, Carbon::parse('2026-12-04'));
        $rows = collect($parsed['rows'])->keyBy('mpn');

        $this->assertFalse($parsed['has_purchase']);
        $this->assertSame([], $parsed['offline']);
        $this->assertSame([743.8, null, 'prijsverhoging'], [$rows['LH5075UHS-B2AG']['msrp'], $rows['LH5075UHS-B2AG']['purchase_price'], $rows['LH5075UHS-B2AG']['note']]);
        $this->assertSame('prijs gelijk · Vanaf 10 stuks op SBO', $rows['TW1025LASC-B3PNR']['note']);
        $this->assertSame('4948570000259', $rows['LE11566UHSB-B1AG']['ean']);
        $this->assertSame(8263.64, $rows['LE11566UHSB-B1AG']['msrp']);
    }

    public function test_both_mails_become_price_lists_and_the_newest_price_counts(): void
    {
        $shop = Product::create(['name' => 'iiyama LH5075UHS', 'brand' => 'iiyama', 'sku' => 'LH5075UHS-B2AG', 'ean' => '4948570000241', 'woo_id' => 1]);
        $offline = Product::create(['name' => 'iiyama TE8612MIS', 'brand' => 'iiyama', 'sku' => 'TE8612MIS-B3AG', 'ean' => '4948570000999', 'woo_id' => 2]);

        $new = $this->mail(self::NEW_LIST, 'FW: Wijzigingen n.a.v. nieuwe prijslijst');
        $increase = $this->mail(self::INCREASE, 'FW: Wijzigingen n.a.v. prijslijst ingaande op 2 november 2026');
        $this->assertSame(['price_list', 'price_list'], [$new->kind, $increase->kind]);

        $feb = app(PriceMailReader::class)->read($new);
        $nov = app(PriceMailReader::class)->read($increase);

        $this->assertFalse($feb->is_range);   // part of the range only
        $this->assertSame(['2026-02-16', '2026-11-02'], [$feb->valid_from->toDateString(), $nov->valid_from->toDateString()]);
        $this->assertStringContainsString('met verwachte inkoop, 2 offline te halen', $new->fresh()->note);

        // Newest per brand: the November increase replaces the February advice price (and its old purchase).
        BrandTerm::where('brand', 'iiyama')->update(['discount_percent' => 10]);
        app(PurchasePrice::class)->flush();
        $price = app(PurchasePrice::class)->forEan('4948570000241');
        $this->assertSame(743.8, $price['discount']['msrp']);
        $this->assertNull($price['bid']);   // the February "expected purchase" of 560 no longer counts

        $this->assertSame('Nieuwe prijsinformatie iiyama: 1 EOL, 2 nieuw', Task::where('subject_id', $feb->id)->value('title'));

        $this->actingAs(User::factory()->create());
        Livewire::test(EditPriceList::class, ['record' => $feb->getRouteKey()])
            ->assertActionHidden('range_missing')
            ->assertActionHasLabel('range_eol', 'EOL volgens de fabrikant (1)')
            ->callAction('range_eol');
        $this->assertStringContainsString('offline te halen', $offline->fresh()->phase_out_reason);
        $this->assertNull($shop->fresh()->phase_out_proposed_at);

        // Read twice: no second list.
        app(PriceMailReader::class)->read($new->fresh());
        $this->assertSame(2, PriceList::count());
    }

    public function test_postvak_button_for_mail_that_came_in_earlier(): void
    {
        $mail = $this->mail(self::INCREASE, 'FW: Wijzigingen n.a.v. prijslijst ingaande op 2 november 2026');
        $mail->update(['kind' => 'other']);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

        Livewire::test(ListInboundMails::class)
            ->callTableAction('read_price', $mail)
            ->assertNotified();

        $this->assertSame('price_list', $mail->fresh()->kind);
        $this->assertSame(1, PriceList::count());
    }
}
