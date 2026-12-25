<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MusicRasiRaga extends Model
{
    protected $table = 'music_rasi_ragas';

    protected $fillable = ['rasi_id','raga_id','display_order','status'];

    public function rasi(): BelongsTo
    {
        return $this->belongsTo(MusicRasi::class, 'rasi_id');
    }

    public function raga(): BelongsTo
    {
        return $this->belongsTo(MusicRaga::class, 'raga_id');
    }
}
