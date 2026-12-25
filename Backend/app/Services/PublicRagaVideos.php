<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PublicRagaVideos
{
    public function collections(array $recommendations, bool $references = false): array
    {
        $numbers = array_unique(array_column($recommendations, 'raga_number'));
        if (! $numbers) {
            return [];
        }

        $names = DB::table('music_melakarta_raga_details')
            ->whereIn('raga_number', $numbers)->pluck('raga_name_en', 'raga_number');
        $videos = DB::table('music_melakarta_raga_videos as m')
            ->join('music_melakarta_videos as v', 'v.youtube_video_id', '=', 'm.youtube_video_id')
            ->whereIn('m.raga_number', $numbers)
            ->where('m.status', 'PUBLISH')->where('v.status', 'PUBLISH')
            ->where('m.review_status', '<>', 'PENDING_REVIEW')
            ->orderBy('m.display_order')->orderBy('m.id')
            ->get(['m.raga_number', 'm.category', 'm.display_title', 'v.youtube_video_id',
                'v.title', 'v.movie_name', 'v.composer', 'v.embed_status', ...($references ? ['m.source_references'] : [])])
            ->filter(fn ($v) => preg_match('/^[A-Za-z0-9_-]{11}$/D', $v->youtube_video_id))
            ->groupBy('raga_number');

        return array_map(fn ($r) => $r + [
            'raga_name_en' => $names->get($r['raga_number']),
            'videos' => $videos->get($r['raga_number'], collect())->values()->all(),
        ], $recommendations);
    }
}
