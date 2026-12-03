<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A proposed text for one field of a product, next to what is there now. */
class ContentProposal extends Model
{
    protected $guarded = [];

    public const FIELDS = [
        'description' => 'Omschrijving',
        'short_description' => 'Korte omschrijving',
        'seo_title' => 'SEO-titel',
        'seo_description' => 'Metabeschrijving',
        'focus_keyword' => 'Focus keyphrase',
    ];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'proposed');
    }

    /** Take the proposal over: the product's field gets the proposed text (content becomes a concept). */
    public function accept(): void
    {
        if ($this->status !== 'proposed') {
            return;
        }

        $this->product->update([$this->field => $this->proposed_value]);
        $this->update(['status' => 'accepted', 'decided_at' => now(), 'decided_by_user_id' => auth()->id()]);
    }

    public function reject(): void
    {
        if ($this->status === 'proposed') {
            $this->update(['status' => 'rejected', 'decided_at' => now(), 'decided_by_user_id' => auth()->id()]);
        }
    }
}
