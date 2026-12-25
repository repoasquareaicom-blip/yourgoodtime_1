<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MusicSong extends Model
{
    protected $table = 'music_songs';

    protected $fillable = [
        'music_director_id','song_name_en','song_name_ta','movie_name_en','movie_name_ta','youtube_url','youtube_video_id','singer','lyricist','composer','release_year','description_en','description_ta','is_featured','status','is_cinema','is_carnatic','is_lyricist','is_raaga_shades',
    ];

    public function director(): BelongsTo
    {
        return $this->belongsTo(MusicDirector::class, 'music_director_id');
    }

    public function rasiSongs(): HasMany
    {
        return $this->hasMany(MusicRasiSong::class, 'song_id');
    }

    public function songRagas(): HasMany
    {
        return $this->hasMany(MusicSongRaga::class, 'song_id');
    }
}
