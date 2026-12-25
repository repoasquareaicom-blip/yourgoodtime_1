<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MusicSongRaga extends Model
{
    protected $table = 'music_song_ragas';

    protected $fillable = [
        'song_id',
        'raga_id',
        'association_type',
        'display_order',
        'status',
    ];

    public function song(): BelongsTo
    {
        return $this->belongsTo(MusicSong::class, 'song_id');
    }

    public function raga(): BelongsTo
    {
        return $this->belongsTo(MusicRaga::class, 'raga_id');
    }
}
