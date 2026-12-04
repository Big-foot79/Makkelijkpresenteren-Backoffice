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
        $tracked = null;

        JobRun::track('mail.fetch', 'Mailbox ophalen', function (JobRun $run) use ($fetcher, &$tracked) {
            $tracked = $run;

            return $fetcher->run($run);
        });

        // Every 10 minutes "0 new messages" buries the runs that matter: keep a run only when mail came in or
        // something went wrong (a failure throws above and stays).
        if ($tracked && $fetcher->lastNew === 0) {
            $tracked->delete();
        }
    }
}
