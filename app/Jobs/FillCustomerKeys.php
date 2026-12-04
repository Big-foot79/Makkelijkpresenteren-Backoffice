<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Models\WooOrder;
use App\Shop\WooClient;
use App\Support\CustomerKey;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Once, for orders from before the customer key: read customer number and e-mail address from WooCommerce
 * (only reading), store the number and the key. The e-mail address itself is not stored or logged.
 */
class FillCustomerKeys implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function handle(): void
    {
        JobRun::track('shop.customer_keys', 'Klantsleutels aanvullen', function (JobRun $run) {
            $known = WooOrder::query()->pluck('id', 'woo_id');
            $filled = 0;

            foreach (WooClient::make()->paginate('orders', ['_fields' => 'id,customer_id,billing']) as $o) {
                if (! isset($known[$o['id']])) {
                    continue;
                }

                $filled += WooOrder::query()->whereKey($known[$o['id']])->update([
                    'customer_id' => ((int) ($o['customer_id'] ?? 0)) ?: null,
                    'customer_key' => CustomerKey::for($o['billing']['email'] ?? null),
                ]);
            }

            return "{$filled} bestellingen kregen klantnummer en klantsleutel";
        });
    }
}
