<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Models\Product;
use App\Models\ShopConnection;
use App\Shop\ShopContent;
use App\Shop\WooClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Takes over the shop's content (texts, images, attributes, categories, SEO) for linked products without content. Only reads the shop. */
class TakeOverShopContent implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function handle(): void
    {
        if (! Product::query()->whereNotNull('woo_id')->whereNull('content_status')->exists()) {
            return;
        }

        JobRun::track(
            type: 'shop.content.takeover',
            label: 'Productinhoud overnemen uit de webshop',
            work: fn (JobRun $run) => (new ShopContent(WooClient::make()))->takeOver($run),
            subject: ShopConnection::current(),
        );
    }
}
