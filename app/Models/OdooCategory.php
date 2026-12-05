<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A product category in Odoo (read-only copy), e.g. "Video / Signage / Display". */
class OdooCategory extends Model
{
    protected $guarded = [];

    /** @return array<int, string> odoo_id => name, for selects */
    public static function options(): array
    {
        return self::query()->orderBy('name')->pluck('name', 'odoo_id')->all();
    }
}
