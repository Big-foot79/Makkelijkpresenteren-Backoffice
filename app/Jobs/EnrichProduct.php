<?php

namespace App\Jobs;

use App\Enrichment\Enricher;
use App\Models\JobRun;
use App\Models\Product;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Fills a product's content from Icecat as a concept. */
class EnrichProduct implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    /** @param list<string> $parts */
    public function __construct(
        public int $productId,
        public array $parts = ['texts', 'images', 'specifications'],
        public bool $replace = false,
        public bool $refresh = false,
    ) {}

    public function handle(Enricher $enricher): void
    {
        $product = Product::findOrFail($this->productId);

        JobRun::track(
            type: 'enrich.icecat',
            label: 'Icecat: '.str($product->name)->limit(60),
            work: fn (JobRun $run) => $enricher->enrich($product, $run, $this->parts, $this->replace, $this->refresh),
            subject: $product,
            input: ['product_id' => $product->id, 'parts' => $this->parts, 'replace' => $this->replace],
        );
    }
}
