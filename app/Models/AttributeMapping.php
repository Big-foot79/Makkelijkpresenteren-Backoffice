<?php

namespace App\Models;

use App\Models\Concerns\RecordsChanges;
use Illuminate\Database\Eloquent\Model;

/** Which Icecat feature(s) fill which WooCommerce attribute. */
class AttributeMapping extends Model
{
    use RecordsChanges;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'features' => 'array',
            'combine' => 'boolean',
        ];
    }
}
