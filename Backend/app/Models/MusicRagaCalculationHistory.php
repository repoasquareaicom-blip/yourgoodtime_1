<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicRagaCalculationHistory extends Model
{
    protected $table = 'music_raga_calculation_history';

    protected $fillable = [
        'admin_user_id',
        'calculated_at',
        'calculation_timezone',
        'date_of_birth',
        'time_of_birth',
        'birth_timezone',
        'place_of_birth',
        'country',
        'country_code',
        'latitude',
        'longitude',
        'lagna_code',
        'lagna_name_en',
        'lagna_name_ta',
        'lagna_sign',
        'planetary_positions_json',
        'planet_houses_json',
        'dasha_at_calculation_json',
        'bhukti_at_calculation_json',
        'timeline_json',
        'dasha_bhukti_recommendation_json',
        'api_call_count',
        'source',
        'access_source',
    ];

    protected $casts = [
        'calculated_at' => 'datetime',
        'date_of_birth' => 'date',
        'latitude' => 'float',
        'longitude' => 'float',
        'planetary_positions_json' => 'array',
        'planet_houses_json' => 'array',
        'dasha_at_calculation_json' => 'array',
        'bhukti_at_calculation_json' => 'array',
        'timeline_json' => 'array',
        'dasha_bhukti_recommendation_json' => 'array',
        'api_call_count' => 'integer',
    ];
}
