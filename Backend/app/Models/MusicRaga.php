<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MusicRaga extends Model
{
    protected $table = 'music_ragas';

    protected $fillable = ['raga_name_en','raga_name_ta','description_en','description_ta','arohanam','avarohanam','status'];

    public function rasiRagas(): HasMany
    {
        return $this->hasMany(MusicRasiRaga::class, 'raga_id');
    }
}
