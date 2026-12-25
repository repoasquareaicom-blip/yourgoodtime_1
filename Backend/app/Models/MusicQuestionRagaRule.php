<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicQuestionRagaRule extends Model
{
    protected $table = 'music_question_raga_rules';

    public $timestamps = false;

    protected $fillable = [
        'lagna_code',
        'question_code',
        'lord_planet',
        'lord_house',
        'raga_1_number',
        'raga_2_number',
        'raga_3_number',
        'source_excel_row',
    ];
}
