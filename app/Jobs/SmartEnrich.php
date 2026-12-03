<?php

namespace App\Jobs;

use App\Enrichment\ApplicationAdvisor;
use App\Enrichment\MountAdvisor;
use App\Models\JobRun;
use App\Models\Product;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Mount advice and "Geschikt voor" proposals, for one product or all. Proposals only; nothing is published. */
class SmartEnrich implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public ?int $productId = null) {}

    public function uniqueId(): string
    {
        return (string) ($this->productId ?? 'all');
    }

    public function handle(MountAdvisor $mounts, ApplicationAdvisor $applications): void
    {
        JobRun::track(
            type: 'enrich.smart',
            label: 'Montage-advies en "Geschikt voor"'.($this->productId ? ' (1 product)' : ''),
            work: function (JobRun $run) use ($mounts, $applications) {
                $products = Product::query()->whereNotNull('content_status')
                    ->when($this->productId, fn ($q) => $q->whereKey($this->productId))->get();

                $newApplications = $products->sum(fn (Product $p) => $applications->apply($p));
                $newMounts = $mounts->run($products);

                return "{$newMounts} nieuwe montagevoorstellen, {$newApplications} nieuwe 'Geschikt voor'-voorstellen";
            },
        );
    }
}
