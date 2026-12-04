<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogImportPreview extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['decisions' => 'array', 'summary' => 'array', 'lease_until' => 'datetime',
            'revision' => 'integer', 'progress' => 'integer', 'attempts' => 'integer'];
    }
}
