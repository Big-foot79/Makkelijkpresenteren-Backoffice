<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\InboundMails\InboundMailResource;
use App\Filament\Resources\InboundMails\Pages\ListInboundMails;
use App\Inbox\GraphMailbox;
use App\Inbox\MailFetcher;
use App\Jobs\FetchMailbox;
use App\Models\InboundMail;
use App\Models\JobRun;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5a: reading the Microsoft 365 mailbox. Fictional messages. */
class MailboxTest extends TestCase
{
    use RefreshDatabase;

    private bool $wrongSecret = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        Setting::write('mail.tenant_id', 'tenant-1');
        Setting::write('mail.client_id', 'client-1');
        Setting::write('mail.client_secret', 'geheim', secret: true);
        Setting::write('mail.mailbox', 'bids@voorbeeld.nl');

        Http::fake([
            'login.microsoftonline.com/*' => fn () => $this->wrongSecret
                ? Http::response(['error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: x"], 401)
                : Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            'graph.microsoft.com/v1.0/users/bids%40voorbeeld.nl/mailFolders/inbox/messages*' => Http::response(['value' => [
                $this->message('m1', '<q1@also>', 'Sales Quote QT-1001 iiyama', 'quotes@also.com', true),
                $this->message('m2', '<n1@lg>', 'Nieuwsbrief december', 'nieuws@lg.com', false),
                $this->message('m3', '<r1@iiyama>', 'Assortiment Q1', 'sales@iiyama.com', true),
            ]]),
            'graph.microsoft.com/v1.0/users/bids%40voorbeeld.nl/messages/m1/attachments' => Http::response(['value' => [
                ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => 'QT-1001.pdf', 'contentType' => 'application/pdf', 'size' => 4, 'isInline' => false, 'contentBytes' => base64_encode('%PDF')],
                ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => 'logo.png', 'contentType' => 'image/png', 'size' => 3, 'isInline' => true, 'contentBytes' => base64_encode('png')],
            ]]),
            'graph.microsoft.com/v1.0/users/bids%40voorbeeld.nl/messages/m3/attachments' => Http::response(['value' => [
                ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => '../../iiyama range.xlsx', 'contentType' => 'application/vnd.ms-excel', 'size' => 4, 'isInline' => false, 'contentBytes' => base64_encode('xlsx')],
            ]]),
            'graph.microsoft.com/v1.0/users/bids%40voorbeeld.nl/mailFolders/inbox?*' => Http::response(['displayName' => 'Postvak IN', 'totalItemCount' => 12]),
        ]);
    }

    private function message(string $id, string $internetId, string $subject, string $from, bool $attachments): array
    {
        return ['id' => $id, 'internetMessageId' => $internetId, 'subject' => $subject, 'from' => ['emailAddress' => ['address' => $from, 'name' => 'Afzender']],
            'receivedDateTime' => '2026-12-03T10:00:00Z', 'hasAttachments' => $attachments, 'body' => ['contentType' => 'text', 'content' => "Beste,\nZie bijlage."]];
    }

    public function test_messages_are_stored_once_with_their_attachments_and_recognised(): void
    {
        (new FetchMailbox)->handle(app(MailFetcher::class));
        (new FetchMailbox)->handle(app(MailFetcher::class));   // again: no duplicates

        $this->assertSame(3, InboundMail::count());
        $this->assertSame('3 nieuwe berichten', JobRun::where('type', 'mail.fetch')->oldest('id')->value('summary'));
        $this->assertSame('0 nieuwe berichten', JobRun::where('type', 'mail.fetch')->latest('id')->value('summary'));

        $quote = InboundMail::where('internet_message_id', '<q1@also>')->sole();
        $this->assertSame('bid_quote', $quote->kind);
        $this->assertSame(['QT-1001.pdf'], array_column($quote->attachments, 'name'));   // inline logo skipped
        Storage::disk('local')->assertExists($quote->attachments[0]['path']);

        $range = InboundMail::where('internet_message_id', '<r1@iiyama>')->sole();
        $this->assertSame('range_list', $range->kind);
        $this->assertSame("inbox/{$range->id}/0.xlsx", $range->attachments[0]['path']);   // never the sender's path
        $this->assertSame('other', InboundMail::where('internet_message_id', '<n1@lg>')->value('kind'));

        // Only reads: no other method than GET besides the token request.
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' && ! str_contains($r->url(), 'login.microsoftonline.com'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'login.microsoftonline.com/tenant-1/') && $r['client_secret'] === 'geheim' && $r['scope'] === 'https://graph.microsoft.com/.default');
    }

    public function test_screen_test_and_attachments_for_admins_only(): void
    {
        (new FetchMailbox)->handle(app(MailFetcher::class));
        $quote = InboundMail::where('kind', 'bid_quote')->sole();

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin);
        Livewire::test(ListInboundMails::class)
            ->assertCanSeeTableRecords(InboundMail::all())
            ->callAction('test')
            ->assertNotified('Verbinding gelukt');
        $this->get(InboundMailResource::getUrl('view', ['record' => $quote]))->assertOk()->assertSee('QT-1001.pdf');
        $this->get(route('inbox.attachment', [$quote, 0]))->assertOk()->assertDownload('QT-1001.pdf');

        $this->actingAs(User::factory()->create(['role' => UserRole::Staff]));
        $this->get(route('inbox.attachment', [$quote, 0]))->assertForbidden();
    }

    public function test_a_wrong_secret_says_what_to_check(): void
    {
        $this->wrongSecret = true;
        cache()->flush();

        $this->expectExceptionMessage('AADSTS7000215: Invalid client secret provided.');
        app(GraphMailbox::class)->check();
    }
}
