<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "This mount fits this display", with the reason; a person accepts or rejects it. */
class MountSuggestion extends Model
{
    protected $guarded = [];

    public const STATUSES = [
        'proposed' => 'Voorstel',
        'accepted' => 'Geaccepteerd',
        'rejected' => 'Afgewezen',
    ];

    public function display(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'display_id');
    }

    public function mount(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'mount_id');
    }
}
