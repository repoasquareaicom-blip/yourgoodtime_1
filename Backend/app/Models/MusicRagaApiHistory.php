<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicRagaApiHistory extends Model
{
    protected $table = 'music_raga_api_history';

    public $timestamps = false;

    protected $fillable = [
        'request_id',
        'horoscope_history_id',
        'recommendation_history_id',
        'access_source',
        'provider',
        'api_name',
        'attempt_no',
        'request_payload',
        'response_payload',
        'http_status',
        'status',
        'error_code',
        'error_message',
        'response_time_ms',
        'response_size_bytes',
        'payload_expires_at',
        'created_at',
    ];

    protected $casts = [
        'horoscope_history_id' => 'integer',
        'recommendation_history_id' => 'integer',
        'attempt_no' => 'integer',
        'http_status' => 'integer',
        'response_time_ms' => 'integer',
        'response_size_bytes' => 'integer',
        'payload_expires_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
