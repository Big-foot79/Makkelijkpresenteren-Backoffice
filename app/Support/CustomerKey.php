<?php

namespace App\Support;

use App\Models\Setting;

/**
 * The customer key: an HMAC-SHA256 of the lower-cased e-mail address with a secret of the backoffice. The same
 * address always gives the same key, so repeat customers (also guests) are recognised, while the address itself
 * is never stored and cannot be computed back. The secret is made once and kept encrypted; if it were lost, new
 * orders would get other keys (no data is lost, only the link with older orders).
 */
class CustomerKey
{
    public static function for(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return $email === '' || ! str_contains($email, '@') ? null : hash_hmac('sha256', $email, self::secret());
    }

    private static function secret(): string
    {
        if (! Setting::isSet('customer.key_secret')) {
            Setting::write('customer.key_secret', bin2hex(random_bytes(32)), secret: true);
        }

        return (string) Setting::read('customer.key_secret');
    }
}
