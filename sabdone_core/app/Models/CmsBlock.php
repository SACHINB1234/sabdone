<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CmsBlock extends Model
{
    protected $fillable = ['key', 'title', 'content', 'image_url', 'is_published'];

    protected function casts(): array
    {
        return ['is_published' => 'boolean'];
    }
}
