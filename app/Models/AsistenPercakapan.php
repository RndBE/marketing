<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AsistenPercakapan extends Model
{
    protected $table = 'asisten_percakapan';

    protected $fillable = ['user_id', 'judul', 'pesan'];

    protected $casts = ['pesan' => 'array'];
}
