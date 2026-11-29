<?php

namespace App\Models;

use App\Enrichment\IcecatData;
use Illuminate\Database\Eloquent\Model;

class IcecatSheet extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'fetched_at' => 'datetime',
        ];
    }

    public function read(): ?IcecatData
    {
        return $this->status === 'ok' && $this->data ? new IcecatData($this->data) : null;
    }
}
