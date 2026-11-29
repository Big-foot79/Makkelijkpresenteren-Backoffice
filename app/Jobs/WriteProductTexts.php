<?php

namespace App\Jobs;

use App\Enrichment\AiWriter;
use App\Models\JobRun;
use App\Models\Product;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Writes a product's texts with AI, as a concept. */
class WriteProductTexts implements ShouldQueue
{
    use Queueable;

    public int $timeout = 180;

    public int $tries = 1;

    /** @param list<string> $parts */
    public function __construct(public int $productId, public array $parts = ['description', 'short_description', 'seo']) {}

    public function handle(AiWriter $writer): void
    {
        $product = Product::findOrFail($this->productId);

        JobRun::track(
            type: 'enrich.ai',
            label: 'AI-teksten: '.str($product->name)->limit(60),
            work: fn (JobRun $run) => $writer->write($product, $run, $this->parts),
            subject: $product,
            input: ['product_id' => $product->id, 'parts' => $this->parts],
        );
    }
}
