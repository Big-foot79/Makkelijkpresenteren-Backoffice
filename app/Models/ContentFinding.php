<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentFinding extends Model
{
    protected $guarded = [];

    public const TYPES = [
        'other_brand' => 'Ander merk in de tekst',
        'foreign_link' => 'Link naar andere site',
        'leftover' => 'Restant van AI of sjabloon',
        'ai_phrase' => 'Klinkt als AI',
        'duplicate' => 'Zelfde tekst als ander product',
        'seo_missing' => 'SEO-veld leeg',
        'seo_length' => 'SEO-veld te lang',
        'focus_missing' => 'Focus keyphrase niet in SEO-titel',
    ];

    public const SEVERITIES = [
        'high' => 'Hoog',
        'medium' => 'Middel',
        'low' => 'Laag',
    ];

    protected function casts(): array
    {
        return ['ignored_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('ignored_at');
    }
}
