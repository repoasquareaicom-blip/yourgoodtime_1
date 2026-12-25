<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicDashaBhuktiRule extends Model
{
    protected $table = 'music_dasha_bhukti_rules';

    public $timestamps = false;

    protected $fillable = [
        'lagna_code',
        'dasha_lord',
        'dasha_house',
        'bhukti_lord',
        'bhukti_house',
        'raga_1_number',
        'raga_2_number',
        'raga_3_number',
        'source_serial',
    ];
}
