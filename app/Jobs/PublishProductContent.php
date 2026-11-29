<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Models\Product;
use App\Shop\ShopContent;
use App\Shop\WooClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Publishes one product's content to the shop (creating it there when new), then syncs price and availability. */
class PublishProductContent implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public int $productId) {}

    public function handle(): void
    {
        $product = Product::findOrFail($this->productId);

        JobRun::track(
            type: 'shop.content.publish',
            label: 'Publiceren: '.str($product->name)->limit(60),
            work: fn (JobRun $run) => (new ShopContent(WooClient::make()))->publish($product, $run),
            subject: $product,
            input: ['product_id' => $product->id],
        );

        SyncShopProducts::dispatch([$product->id]);
    }
}
