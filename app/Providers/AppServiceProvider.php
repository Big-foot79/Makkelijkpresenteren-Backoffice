<?php

namespace App\Providers;

use App\Pricing\PurchasePrice;
use App\Support\Actor;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use phpseclib3\Crypt\RSA;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Purchase prices are cached per request or job.
        $this->app->scoped(PurchasePrice::class);
    }

    /**
     * Bootstrap any application services.
     */
    /**
     * OAuth for the Claude connector (laravel/mcp + Passport). The keys live on the persistent storage volume
     * that all containers share, and are made once when missing (with a lock, as several containers start).
     */
    private function bootPassport(): void
    {
        $dir = storage_path('app/private/oauth');
        Passport::loadKeysFrom($dir);
        Passport::authorizationView('mcp::authorize');
        Passport::tokensExpireIn(now()->addDay());
        Passport::refreshTokensExpireIn(now()->addDays(30));

        if (! file_exists($dir.'/oauth-private.key')) {
            rescue(function () use ($dir) {
                File::ensureDirectoryExists($dir, 0700);
                $lock = fopen($dir.'/.lock', 'c');

                if ($lock && flock($lock, LOCK_EX)) {
                    if (! file_exists($dir.'/oauth-private.key')) {
                        $key = RSA::createKey(4096);
                        file_put_contents($dir.'/oauth-private.key', (string) $key);
                        file_put_contents($dir.'/oauth-public.key', (string) $key->getPublicKey());
                        chmod($dir.'/oauth-private.key', 0600);
                        chmod($dir.'/oauth-public.key', 0600);   // the OAuth library wants 600 or 660
                    }
                    flock($lock, LOCK_UN);
                }
            }, report: true);
        }
    }

    public function boot(): void
    {
        $this->bootPassport();

        // Remember who queued a job (also through follow-up jobs), so its run shows who started it
        // instead of "Planning".
        Queue::createPayloadUsing(fn () => ['started_by' => Actor::startedBy()]);
        Event::listen(JobProcessing::class, fn (JobProcessing $e) => Actor::setStartedBy($e->job->payload()['started_by'] ?? null));
        Event::listen(JobProcessed::class, fn () => Actor::setStartedBy(null));
        Event::listen(JobFailed::class, fn () => Actor::setStartedBy(null));
    }
}
