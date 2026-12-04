<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mcp\Servers\BackofficeServer;
use App\Mcp\Tools\ListBids;
use App\Mcp\Tools\ListInboundMails;
use App\Mcp\Tools\ListLinkReport;
use App\Mcp\Tools\ListPriceLists;
use App\Mcp\Tools\ListQuotes;
use App\Mcp\Tools\ReadInboundMail;
use App\Models\Bid;
use App\Models\InboundMail;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use App\Models\WooProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The read tools for the mailbox, price lists, bids and quotes. Fictional data. */
class McpReadToolsTest extends TestCase
{
    use RefreshDatabase;

    private function agent(): User
    {
        return User::factory()->create(['role' => UserRole::Agent]);
    }

    public function test_mailbox_with_spreadsheet_rows(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('inbox/1/0.csv', "Model;EAN;Prijs\nXX100;8806000000017;199,00\n");
        $mail = InboundMail::create(['graph_id' => 'g', 'internet_message_id' => '<m>', 'from_address' => 'sales@fabrikant.test', 'subject' => 'Assortiment Q1',
            'received_at' => now(), 'body_text' => 'Beste, het nieuwe assortiment.', 'kind' => 'range_list',
            'attachments' => [['name' => 'range.csv', 'content_type' => 'text/csv', 'size' => 40, 'path' => 'inbox/1/0.csv']]]);

        BackofficeServer::actingAs($this->agent())->tool(ListInboundMails::class, ['search' => 'Assortiment'])
            ->assertOk()->assertSee('Assortiment Q1')->assertSee('range.csv');

        BackofficeServer::actingAs($this->agent())->tool(ReadInboundMail::class, ['id' => $mail->id])
            ->assertOk()->assertSee('het nieuwe assortiment')->assertSee('8806000000017')->assertSee('199,00');
    }

    public function test_price_lists_bids_and_quotes(): void
    {
        $list = PriceList::create(['name' => 'LG Q3', 'brand' => 'LG', 'file_path' => 'x.xlsx', 'status' => 'imported', 'is_range' => true]);
        $list->items()->create(['ean' => '8806000000024', 'mpn' => '43XX200', 'note' => 'EOL `26 Jan', 'purchase_price' => 400]);
        $list->items()->create(['ean' => '8806000000031', 'mpn' => '55XX300', 'purchase_price' => 700]);

        BackofficeServer::actingAs($this->agent())->tool(ListPriceLists::class, ['id' => $list->id, 'search' => 'EOL'])
            ->assertOk()->assertSee('43XX200')->assertDontSee('55XX300');

        $product = Product::create(['name' => 'iiyama LH5541UHS', 'sku' => 'LH5541UHS-B2', 'woo_id' => 5, 'webshop_price' => 1000]);
        $bid = Bid::create(['number' => 'QT1', 'end_customer' => 'Gemeente Voorbeeld', 'valid_until' => today()->addMonth()]);
        $bid->lines()->create(['product_id' => $product->id, 'min_quantity' => 2, 'unit_price' => 800]);
        BackofficeServer::actingAs($this->agent())->tool(ListBids::class, ['customer' => 'Voorbeeld'])
            ->assertOk()->assertSee('QT1')->assertSee('iiyama LH5541UHS');

        $quote = Quote::create(['company' => 'Voorbeeld B.V.', 'contact_email' => 'geheim@voorbeeld.test']);
        $quote->lines()->create(['product_id' => $product->id, 'quantity' => 2, 'quote_price' => 900]);
        BackofficeServer::actingAs($this->agent())->tool(ListQuotes::class, [])
            ->assertOk()->assertSee('Voorbeeld B.V.')->assertDontSee('geheim@voorbeeld.test');
    }

    public function test_link_report(): void
    {
        WooProduct::create(['woo_id' => 11, 'name' => 'Beugel Voorbeeld 55', 'sku' => 'BV-55', 'match_status' => 'no_ean']);
        WooProduct::create(['woo_id' => 12, 'name' => 'Scherm Voorbeeld 65', 'sku' => 'SV-65', 'match_status' => 'ean_suggested', 'suggested_ean' => '8806000000048', 'suggested_from' => 'ALSO']);
        WooProduct::create(['woo_id' => 13, 'name' => 'Scherm Gekoppeld', 'ean' => '8806000000055', 'match_status' => 'linked']);

        BackofficeServer::actingAs($this->agent())->tool(ListLinkReport::class, [])
            ->assertOk()->assertSee('no_ean')->assertDontSee('Beugel Voorbeeld');

        BackofficeServer::actingAs($this->agent())->tool(ListLinkReport::class, ['status' => 'ean_suggested'])
            ->assertOk()->assertSee('8806000000048')->assertSee('ALSO')->assertDontSee('Beugel Voorbeeld')->assertDontSee('Scherm Gekoppeld');
    }
}
