<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A message read from the backoffice mailbox (phase 5). */
class InboundMail extends Model
{
    protected $guarded = [];

    public const KINDS = [
        'bid_quote' => 'Bid / quote',
        'range_list' => 'Assortimentslijst',
        'price_list' => 'Prijsinformatie',
        'other' => 'Overig',
    ];

    public const STATUSES = [
        'new' => 'Nieuw',
        'processed' => 'Verwerkt',
        'ignored' => 'Genegeerd',
    ];

    protected function casts(): array
    {
        return ['attachments' => 'array', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
    }
}
