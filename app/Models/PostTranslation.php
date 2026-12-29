<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostTranslation extends Model
{
    protected $fillable = ['language', 'source_hash'];

    protected $hidden = ['reviewed_by', 'created_at', 'updated_at'];

    protected $appends = ['origin'];

    public function getOriginAttribute(): string
    {
        return $this->reviewed_by === null ? 'machine' : 'reviewed';
    }
}
