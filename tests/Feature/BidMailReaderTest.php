<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Filament\Resources\InboundMails\Pages\ListInboundMails;
use App\Inbox\BidMailReader;
use App\Inbox\MailFetcher;
use App\Models\Bid;
use App\Models\BidRequest;
use App\Models\InboundMail;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5b: a Sales Quote in the mail text becomes a bid. Layout as ALSO sends it; fictional customer. */
class BidMailReaderTest extends TestCase
{
    use RefreshDatabase;

    private function quote(string $rows = "LH6575UHS-B2AG\n\n1\n\n843,76\n\n16-12-2026", string $supplier = 'ALSO Nederland B.V.'): string
    {
        return <<<TXT
            Deze offerte voor Voorbeeld.

            We horen het graag! Fijne werkdag. 😊

            Sales Quote QT80340001 {$supplier}

            Date

            2-12-2026

            Reseller

            Pro-Vision AV

            Hoogeveen

            End-User

            Voorbeeld

            Dorp

            Sales Quote

            QT80340001

            No.

            Description

            Quantity

            Unit Price Excl. VAT

            Valid until

            {$rows}

            Currency

            EUR

            Afname in één keer (deelleveringen niet mogelijk). Kick-Back t.o.v. de distributie/magazijnprijs kan worden geclaimd middels de maandelijkse kick-back claim.

            Aantallen op het bid zijn minimale aantallen.

            Met vriendelijke groet,
            Kind regards,

            Medewerker
            Sales Support Agent
            medewerker@also.com
            TXT;
    }

    private function mail(string $text, string $from = 'martijn@voorbeeld.nl'): InboundMail
    {
        return InboundMail::create(['graph_id' => uniqid(), 'internet_message_id' => uniqid('<'), 'from_address' => $from, 'subject' => 'FW: offerte', 'received_at' => now(), 'body_text' => $text]);
    }

    public function test_parse_the_layout(): void
    {
        $parsed = BidMailReader::parse($this->quote());

        $this->assertSame('QT80340001', $parsed['number']);
        $this->assertSame('ALSO Nederland B.V.', $parsed['supplier']);
        $this->assertSame('Voorbeeld', $parsed['end_customer']);
        $this->assertSame('Dorp', $parsed['city']);
        $this->assertSame([['mpn' => 'LH6575UHS-B2AG', 'description' => null, 'min_quantity' => 1, 'unit_price' => 843.76, 'valid_until' => '2026-12-16']], $parsed['lines']);
        $this->assertTrue($parsed['single_delivery']);
        $this->assertStringContainsString('minimale aantallen', $parsed['conditions']);
        $this->assertStringNotContainsString('Medewerker', $parsed['conditions']);
    }

    public function test_several_rows_with_description_and_thousands(): void
    {
        $rows = "LH6575UHS-B2AG\n\n2\n\n843,76\n\n16-12-2026\n\nTE8612MIS-B3AG\n\nInteractief scherm 86 inch\n\n5\n\n1.843,10\n\n31-12-2026";
        $parsed = BidMailReader::parse($this->quote($rows, 'TD SYNNEX Netherlands B.V.'));

        $this->assertCount(2, $parsed['lines']);
        $this->assertSame(['TE8612MIS-B3AG', 'Interactief scherm 86 inch', 5, 1843.10, '2026-12-31'], array_values($parsed['lines'][1]));
        $this->assertSame('TD SYNNEX Netherlands B.V.', $parsed['supplier']);
    }

    public function test_a_forwarded_quote_becomes_a_bid_and_closes_the_request(): void
    {
        $product = Product::create(['name' => 'iiyama LH6575UHS', 'brand' => 'iiyama', 'sku' => 'LH6575UHS-B2AG', 'ean' => '4948570000657']);
        $request = BidRequest::create(['order_number' => '8001', 'brand' => 'iiyama', 'end_customer' => 'Voorbeeld B.V.', 'status' => 'sent',
            'lines' => [['product_id' => $product->id, 'name' => 'iiyama LH6575UHS', 'mpn' => 'LH6575UHS-B2AG', 'ean' => '4948570000657', 'quantity' => 1]]]);

        $mail = $this->mail($this->quote());
        $this->assertSame('bid_quote', MailFetcher::classify($mail));   // forwarded: recognised by the text
        $bid = app(BidMailReader::class)->read($mail);

        $this->assertSame(Supplier::where('code', 'also')->value('id'), $bid->supplier_id);   // from the quote line, not the sender
        $this->assertSame('iiyama', $bid->brand);
        $this->assertSame('2026-12-16', $bid->valid_until->toDateString());
        $this->assertSame('Plaats eindklant: Dorp', $bid->note);
        $line = $bid->lines()->sole();
        $this->assertSame($product->id, $line->product_id);
        $this->assertSame('843.76', $line->unit_price);

        $this->assertSame('received', $request->fresh()->status);
        $this->assertSame('8001', $bid->fresh()->woo_order_number);
        $this->assertSame('Bid QT80340001 ontvangen: order 8001 bestellen bij ALSO', Task::where('status', TaskStatus::Open)->sole()->title);
        $this->assertSame('processed', $mail->fresh()->status);

        // The same quote again: updated, not doubled.
        app(BidMailReader::class)->read($this->mail($this->quote()));
        $this->assertSame(1, Bid::count());
    }

    public function test_postvak_action_reads_mail_that_came_in_earlier(): void
    {
        $mail = $this->mail($this->quote());
        $mail->update(['kind' => 'other']);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

        Livewire::test(ListInboundMails::class)->callTableAction('read_bid', $mail)->assertNotified('Bid QT80340001 voor Voorbeeld');
        $this->assertSame('bid_quote', $mail->fresh()->kind);
        $this->assertSame(1, Bid::count());
    }
}
