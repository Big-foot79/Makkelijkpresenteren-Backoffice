<?php

namespace Tests\Feature;

use App\Enums\TaskKind;
use App\Enums\UserRole;
use App\Filament\Resources\InboundMails\Pages\ListInboundMails;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Inbox\MailFetcher;
use App\Inbox\RangeMailImporter;
use App\Models\BrandTerm;
use App\Models\InboundMail;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Task;
use App\Models\User;
use App\Pricing\PurchasePrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/** Phase 5f: manufacturer lists from the mailbox, in the layout LG uses. Fictional models, EANs and prices. */
class RangeMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        BrandTerm::create(['brand' => 'LG']);
    }

    /** A workbook like LG's: title, header over two rows, product groups, News with EOL, Hotel TV, LED without EAN. */
    private function workbook(float $price = 400.0, bool $eol = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lg').'.xlsx';
        $w = new Writer;
        $w->openToFile($path);
        $sheet = $w->getCurrentSheet();
        $sheet->setName('Signage');
        foreach ([
            ['', '', 'LG Electronics Benelux inkoopprijslijst geldig vanaf 9-7-2026'],
            ['', 'News', 'Type', '', '', 'Size', 'Managed Acount', 'excl. VAT', 'Download', 'Resolution'],
            ['', '', '', '', 'EAN Code', '', 'Managed Acount', 'MSRP', 'URL', ''],
            ['', "ATS Feb '25", '32XX100', '32XX100.AEU', '8806000000017', '32"', 200.5, 300.75, '', ''],
            ['', 'Basic 4K Displays', '', '', 'EAN Code', '', 'Managed Acount', 'MSRP', 'URL', ''],
            ['', $eol ? 'EOL `26 Jan' : '', '43XX200', '43XX200.AEU', '8806000000024', '43"', $price, 600, 'Website', '3840 x 2160'],
            ['', '500nit,  24/7day', '55XX300', '55XX300.AEU', '8806000000031', '55"', 700, 1050, 'Website', '3840 x 2160'],
        ] as $cells) {
            $w->addRow(Row::fromValues($cells));
        }

        $w->addNewSheetAndMakeItCurrent()->setName('HTV');
        foreach ([
            ['', '', '', '', '', 'LG Electronics Benelux inkoopprijslijst Hotel TV'],
            ['', 'Hotel TV'],
            ['', '', 'Type', 'Model Suffix', 'EAN Code', 'Afmeting', '', 'Technology', 'Managed accounts (Premium price)', 'End User'],
            ['', '', '50HT100', '50HT100.AEU', 8806000000048, "50''", '', 'Hotel TV', 500, 800],
        ] as $cells) {
            $w->addRow(Row::fromValues($cells));
        }

        $w->addNewSheetAndMakeItCurrent()->setName('LED main model');
        $w->addRow(Row::fromValues(['', 'Category', 'Model', 'List Price Gross EUR']));
        $w->addRow(Row::fromValues(['', 'Micro LED', 'LSAB007', 118000]));
        $w->close();

        return $path;
    }

    private function mail(string $file, string $name = 'Pricelist_LG_Business_Solutions_26_3Q_Managed_account.xlsx', string $receivedAt = '2026-07-09'): InboundMail
    {
        $mail = InboundMail::create(['graph_id' => uniqid(), 'internet_message_id' => uniqid('<'), 'from_address' => 'martijn@voorbeeld.nl',
            'subject' => 'FW: Nieuwe prijslijst', 'received_at' => $receivedAt, 'body_text' => 'Zie bijlage']);
        Storage::disk('local')->put("inbox/{$mail->id}/0.xlsx", file_get_contents($file));
        $mail->update(['attachments' => [['name' => $name, 'content_type' => 'application/vnd.ms-excel', 'size' => 1, 'path' => "inbox/{$mail->id}/0.xlsx"]]]);
        $mail->update(['kind' => MailFetcher::classify($mail)]);

        return $mail;
    }

    public function test_brand_by_whole_word(): void
    {
        BrandTerm::create(['brand' => 'LG Electronics']);
        $this->assertSame('LG', RangeMailImporter::brand('Prijslijst LG Electronics Q3'));   // one brand (Merknamen)
        $this->assertSame('LG', RangeMailImporter::brand('Pricelist_LG_Business_Solutions.xlsx'));
        $this->assertNull(RangeMailImporter::brand('Bulgaria pricelist.xlsx'));   // "lg" inside a word
    }

    public function test_an_lg_list_from_the_mail_is_read_with_all_sheets_groups_and_notes(): void
    {
        $onList = Product::create(['name' => 'LG 55XX300', 'brand' => 'LG', 'ean' => '8806000000031', 'woo_id' => 1]);
        $eol = Product::create(['name' => 'LG 43XX200', 'brand' => 'LG', 'ean' => '8806000000024', 'woo_id' => 2]);
        $gone = Product::create(['name' => 'LG oud model', 'brand' => 'LG', 'ean' => '8806000000099', 'woo_id' => 3]);

        $mail = $this->mail($this->workbook());
        $this->assertSame('range_list', $mail->kind);
        app(RangeMailImporter::class)->import($mail);   // the queue runs the import right away in tests

        $list = PriceList::sole();
        $this->assertSame('LG', $list->brand);
        $this->assertTrue($list->is_range && $list->all_sheets);
        $this->assertSame('2026-07-09', $list->valid_from->toDateString());
        $this->assertSame('imported', $list->status);

        $items = $list->items()->get()->keyBy('ean');
        $this->assertSame(['8806000000017', '8806000000024', '8806000000031', '8806000000048'], $items->keys()->map(fn ($k) => (string) $k)->sort()->values()->all());   // LED sheet skipped
        $this->assertSame('400.00', $items['8806000000024']->purchase_price);
        $this->assertSame('600.00', $items['8806000000024']->msrp);
        $this->assertSame('Basic 4K Displays', $items['8806000000024']->category);
        $this->assertSame('Signage', $items['8806000000017']->category);       // before the first group
        $this->assertSame('EOL `26 Jan', $items['8806000000024']->note);
        $this->assertSame('HTV', $items['8806000000048']->category);
        $this->assertSame('500.00', $items['8806000000048']->purchase_price);
        $this->assertSame('50HT100.AEU', $items['8806000000048']->mpn);

        $this->assertSame('processed', $mail->fresh()->status);
        $task = Task::where('kind', TaskKind::Approval)->sole();
        $this->assertSame('Nieuwe assortimentslijst LG: 1 niet meer op de lijst, 1 EOL, 2 nieuw', $task->title);

        // The buttons on the list.
        $this->actingAs(User::factory()->create());
        Livewire::test(EditPriceList::class, ['record' => $list->getRouteKey()])
            ->assertActionHasLabel('range_eol', 'EOL volgens de fabrikant (1)')
            ->callAction('range_eol');
        $this->assertSame('LG: EOL `26 Jan (lijst '.$list->name.')', $eol->fresh()->phase_out_reason);
        $this->assertNull($onList->fresh()->phase_out_proposed_at);
        $this->assertNull($gone->fresh()->phase_out_proposed_at);   // that one is the other button
    }

    public function test_the_next_quarter_replaces_the_prices_of_the_previous_list(): void
    {
        $this->travelTo('2026-07-10');
        app(RangeMailImporter::class)->import($this->mail($this->workbook(price: 380), receivedAt: '2026-04-01'));
        app(RangeMailImporter::class)->import($this->mail($this->workbook(price: 420, eol: false), 'LG_B2B_prijslijst_Q3_2026.xlsx', '2026-07-09'));

        [$q2, $q3] = PriceList::orderBy('id')->get()->all();
        $this->assertSame('2026-07-08', $q2->valid_until->toDateString());
        $this->assertNull($q3->valid_until);
        app(PurchasePrice::class)->flush();
        $this->assertSame(420.0, app(PurchasePrice::class)->forEan('8806000000024')['expected']);   // not the old, lower 380
    }

    public function test_postvak_action_and_unknown_brand_or_old_xls(): void
    {
        $mail = $this->mail($this->workbook(), 'Prijslijst onbekend merk.xlsx');
        $mail->update(['attachments' => array_merge($mail->attachments, [['name' => 'oud.xls', 'content_type' => 'application/vnd.ms-excel', 'size' => 1, 'path' => null]])]);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

        Livewire::test(ListInboundMails::class)->callTableAction('read_range', $mail)->assertNotified('Geen lijst aangemaakt');

        $this->assertSame(0, PriceList::count());
        $this->assertStringContainsString('merk niet herkend', $mail->fresh()->note);
        $this->assertStringContainsString('oud .xls-formaat', $mail->fresh()->note);
    }
}
