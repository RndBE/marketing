<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsistenPercakapan extends Model
{
    protected $table = 'asisten_percakapan';

    protected $fillable = ['user_id', 'judul', 'pesan'];

    protected $casts = ['pesan' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
