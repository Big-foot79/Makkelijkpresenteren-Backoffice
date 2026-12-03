<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoRestoreItem extends Model
{
    protected $guarded = [];

    public const RESULTS = [
        'restored' => 'Hersteld',
        'partly' => 'Deels hersteld',
        'kept' => 'Nieuwe site had al SEO',
        'no_seo' => 'Oude site had geen SEO',
        'not_found' => 'Niet gekoppeld',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
