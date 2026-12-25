<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicQuestionMaster extends Model
{
    protected $table = 'music_question_master';

    protected $primaryKey = 'question_code';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'question_code',
        'display_order',
        'category',
        'question_ta',
        'related_house',
    ];
}
