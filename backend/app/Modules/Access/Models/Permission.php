<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_sensitive' => 'boolean', 'description' => 'array'];
    }
}
