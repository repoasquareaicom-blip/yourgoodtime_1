<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MusicDirector extends Model
{
    protected $table = 'music_directors';

    protected $fillable = ['director_name_en','director_name_ta','description_en','description_ta','image_url','display_order','status'];

    public function songs(): HasMany
    {
        return $this->hasMany(MusicSong::class, 'music_director_id');
    }
}
