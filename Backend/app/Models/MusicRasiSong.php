<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MusicRasiSong extends Model
{
    protected $table = 'music_rasi_songs';

    protected $fillable = ['rasi_id','song_id','display_order','status'];

    public function rasi(): BelongsTo
    {
        return $this->belongsTo(MusicRasi::class, 'rasi_id');
    }

    public function song(): BelongsTo
    {
        return $this->belongsTo(MusicSong::class, 'song_id');
    }
}
