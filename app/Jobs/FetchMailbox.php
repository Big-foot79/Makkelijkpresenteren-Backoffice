<?php

namespace App\Jobs;

use App\Inbox\MailFetcher;
use App\Models\JobRun;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FetchMailbox implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(MailFetcher $fetcher): void
    {
        JobRun::track('mail.fetch', 'Mailbox ophalen', fn (JobRun $run) => $fetcher->run($run));
    }
}
