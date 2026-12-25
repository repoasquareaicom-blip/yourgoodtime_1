<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MusicUploadHistory extends Model
{
    protected $table = 'music_upload_history';

    protected $fillable = [
        'rasi_id',
        'file_name',
        'import_mode',
        'cinema_records',
        'carnatic_records',
        'lyricist_records',
        'total_records',
        'inserted_records',
        'updated_records',
        'duplicate_records',
        'rejected_records',
        'import_status',
        'uploaded_by',
        'error_details',
        'remarks',
    ];

    public function rasi(): BelongsTo
    {
        return $this->belongsTo(MusicRasi::class, 'rasi_id');
    }
}
