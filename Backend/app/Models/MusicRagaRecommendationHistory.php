<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicRagaRecommendationHistory extends Model
{
    protected $table = 'music_raga_recommendation_history';

    public $timestamps = false;

    protected $fillable = [
        'request_id',
        'access_source',
        'actor_type',
        'actor_id',
        'horoscope_history_id',
        'input_mode',
        'action_type',
        'lagna_code',
        'question_code',
        'input_json',
        'result_json',
        'matched_rule_id',
        'status',
        'error_code',
        'error_message',
        'http_status',
        'api_call_count',
        'response_time_ms',
        'created_at',
    ];

    protected $casts = [
        'actor_id' => 'integer',
        'horoscope_history_id' => 'integer',
        'matched_rule_id' => 'integer',
        'http_status' => 'integer',
        'api_call_count' => 'integer',
        'response_time_ms' => 'integer',
        'created_at' => 'datetime',
    ];
}
