<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoMeta extends Model
{
    protected $table = 'seo_meta';

    protected $fillable = ['path', 'title', 'description', 'keywords', 'schema_json'];

    protected function casts(): array
    {
        return ['schema_json' => 'array'];
    }
}
