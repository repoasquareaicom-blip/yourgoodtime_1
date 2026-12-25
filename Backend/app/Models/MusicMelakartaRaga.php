<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicMelakartaRaga extends Model
{
    protected $table = 'music_melakarta_ragas';

    protected $primaryKey = 'raga_number';

    public $incrementing = false;

    protected $keyType = 'int';

    public $timestamps = false;

    protected $fillable = [
        'raga_number',
        'raga_name_ta',
    ];
}
