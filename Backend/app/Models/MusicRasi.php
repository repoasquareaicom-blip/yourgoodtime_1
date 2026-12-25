<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MusicRasi extends Model
{
    protected $table = 'music_rasis';

    protected $fillable = ['rasi_code','rasi_name_en','rasi_name_ta','ruling_planet_en','ruling_planet_ta','swaram_en','swaram_ta','zodiac_symbol','description_en','description_ta','display_order','status'];

    public function rasiRagas(): HasMany
    {
        return $this->hasMany(MusicRasiRaga::class, 'rasi_id');
    }

    public function ragas(): BelongsToMany
    {
        return $this->belongsToMany(MusicRaga::class, 'music_rasi_ragas', 'rasi_id', 'raga_id')
            ->withPivot(['display_order', 'status'])
            ->orderBy('music_rasi_ragas.display_order');
    }

    public function rasiSongs(): HasMany
    {
        return $this->hasMany(MusicRasiSong::class, 'rasi_id');
    }
}