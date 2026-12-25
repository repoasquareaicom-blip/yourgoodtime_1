<?php

namespace App\Services;

use App\Models\MusicBannerMessage;
use App\Models\MusicDirector;
use App\Models\MusicRasi;
use App\Models\MusicRasiRaga;
use App\Models\MusicRasiSong;
use App\Models\MusicSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MusicService
{
    public const STATUS_PUBLISH = 'PUBLISH';

    public function settings(): array
    {
        $rows = MusicSetting::query()
            ->select(['setting_key', 'setting_value'])
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row->setting_key] = (string) $row->setting_value;
        }

        // Music is a permanent website feature. Legacy enablement rows are kept
        // in the response for backward compatibility only; they never gate the
        // module, banner, navigation or guest access.
        $legacyMusicEnabledInDatabase = $this->boolSetting($map, 'music_enabled', false);

        return [
            'music_enabled' => true,
            'music_enabled_in_database' => $legacyMusicEnabledInDatabase,
            'preview_enabled' => false,
            'homepage_banner_enabled' => true,
            'sparkle_animation_enabled' => $this->boolSetting($map, 'sparkle_animation_enabled', true),
            'rotating_messages_enabled' => $this->boolSetting($map, 'rotating_messages_enabled', true),
            'message_rotation_interval' => $this->intSetting($map, 'message_rotation_interval', 6, 2, 60),
            'guest_access_enabled' => true,
            'music_navigation_enabled' => true,
        ];
    }

    public function listPublishedRasis(): Collection
    {
        return MusicRasi::query()
            ->where('status', self::STATUS_PUBLISH)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();
    }

    public function findPublishedRasiByCode(string $rasiCode): ?MusicRasi
    {
        return MusicRasi::query()
            ->where('status', self::STATUS_PUBLISH)
            ->where('rasi_code', $rasiCode)
            ->first();
    }

    public function recommendedRagasForRasi(int $rasiId): Collection
    {
        return MusicRasiRaga::query()
            ->select(['music_rasi_ragas.id', 'music_rasi_ragas.rasi_id', 'music_rasi_ragas.raga_id', 'music_rasi_ragas.display_order'])
            ->join('music_ragas', 'music_ragas.id', '=', 'music_rasi_ragas.raga_id')
            ->join('music_rasis', 'music_rasis.id', '=', 'music_rasi_ragas.rasi_id')
            ->where('music_rasi_ragas.rasi_id', $rasiId)
            ->where('music_rasi_ragas.status', self::STATUS_PUBLISH)
            ->where('music_ragas.status', self::STATUS_PUBLISH)
            ->where('music_rasis.status', self::STATUS_PUBLISH)
            ->orderBy('music_rasi_ragas.display_order')
            ->orderBy('music_rasi_ragas.id')
            ->with(['raga:id,raga_name_en,raga_name_ta'])
            ->get()
            ->map(fn (MusicRasiRaga $row) => $row->raga)
            ->filter()
            ->values();
    }

    public function rasiPayload(MusicRasi $rasi, ?Collection $recommendedRagas = null): array
    {
        $ragas = $recommendedRagas ?? $this->recommendedRagasForRasi((int) $rasi->id);

        return [
            'id' => (int) $rasi->id,
            'code' => (string) $rasi->rasi_code,
            'name_en' => (string) $rasi->rasi_name_en,
            'name_ta' => $rasi->rasi_name_ta,
            'zodiac_symbol' => $rasi->zodiac_symbol,
            'ruling_planet_en' => (string) $rasi->ruling_planet_en,
            'ruling_planet_ta' => $rasi->ruling_planet_ta,
            'swaram_en' => $rasi->swaram_en,
            'swaram_ta' => $rasi->swaram_ta,
            'description_en' => $rasi->description_en,
            'description_ta' => $rasi->description_ta,
            'display_order' => (int) $rasi->display_order,
            'recommended_ragas' => $ragas->map(fn ($raga) => [
                'id' => (int) $raga->id,
                'name_en' => (string) $raga->raga_name_en,
                'name_ta' => $raga->raga_name_ta,
            ])->values()->all(),
        ];
    }

    public function listBannerMessages(): Collection
    {
        return MusicBannerMessage::query()
            ->where('status', self::STATUS_PUBLISH)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get(['id', 'message_en', 'message_ta', 'display_order']);
    }

    public function publishedSongsQuery(int $rasiId): Builder
    {
        return MusicRasiSong::query()
            ->select([
                'music_rasi_songs.id as rasi_song_id',
                'music_rasi_songs.display_order as rasi_song_display_order',
                'music_songs.id as song_id',
                'music_songs.song_name_en',
                'music_songs.song_name_ta',
                'music_songs.movie_name_en',
                'music_songs.movie_name_ta',
                'music_songs.youtube_url',
                'music_songs.youtube_video_id',
                'music_songs.music_director_id',
                'music_songs.singer',
                'music_songs.composer',
                'music_songs.lyricist',
                'music_songs.is_cinema',
                'music_songs.is_carnatic',
                'music_songs.is_lyricist',
                'music_songs.is_raaga_shades',
                'music_directors.director_name_en',
                'music_directors.director_name_ta',
            ])
            ->join('music_songs', 'music_songs.id', '=', 'music_rasi_songs.song_id')
            ->leftJoin('music_directors', 'music_directors.id', '=', 'music_songs.music_director_id')
            ->join('music_rasis', 'music_rasis.id', '=', 'music_rasi_songs.rasi_id')
            ->where('music_rasi_songs.rasi_id', $rasiId)
            ->where('music_rasi_songs.status', self::STATUS_PUBLISH)
            ->where('music_songs.status', self::STATUS_PUBLISH)
            ->where('music_rasis.status', self::STATUS_PUBLISH)
            ->where(function (Builder $builder): void {
                $builder->whereNull('music_songs.music_director_id')
                    ->orWhere('music_directors.status', self::STATUS_PUBLISH);
            });
    }

    public function listSongsForRasi(int $rasiId, ?string $search = null, ?int $directorId = null): Collection
    {
        $query = $this->publishedSongsQuery($rasiId);

        $search = trim((string) $search);
        if ($search !== '') {
            $like = '%' . $this->escapeLike($search) . '%';
            $query->where(function (Builder $builder) use ($like): void {
                $builder->where('music_songs.song_name_en', 'like', $like)
                    ->orWhere('music_songs.song_name_ta', 'like', $like)
                    ->orWhere('music_songs.movie_name_en', 'like', $like)
                    ->orWhere('music_songs.movie_name_ta', 'like', $like);
            });
        }

        if ($directorId) {
            $query->where('music_songs.music_director_id', $directorId);
        }

        $rows = $query
            ->orderBy('music_rasi_songs.display_order')
            ->orderBy('music_rasi_songs.id')
            ->get();

        $ragasBySongId = $this->songRagasForSongIds($rows->pluck('song_id')->map(fn ($id) => (int) $id)->all());
        foreach ($rows as $row) {
            $row->ragas = $ragasBySongId[(int) $row->song_id] ?? [];
        }

        return $rows;
    }

    public function listDirectorsForRasi(int $rasiId): Collection
    {
        return MusicDirector::query()
            ->select(['music_directors.id', 'music_directors.director_name_en', 'music_directors.director_name_ta', 'music_directors.display_order'])
            ->join('music_songs', 'music_songs.music_director_id', '=', 'music_directors.id')
            ->join('music_rasi_songs', 'music_rasi_songs.song_id', '=', 'music_songs.id')
            ->join('music_rasis', 'music_rasis.id', '=', 'music_rasi_songs.rasi_id')
            ->where('music_rasi_songs.rasi_id', $rasiId)
            ->where('music_rasi_songs.status', self::STATUS_PUBLISH)
            ->where('music_songs.status', self::STATUS_PUBLISH)
            ->where('music_directors.status', self::STATUS_PUBLISH)
            ->where('music_rasis.status', self::STATUS_PUBLISH)
            ->distinct()
            ->orderBy('music_directors.display_order')
            ->orderBy('music_directors.director_name_en')
            ->get();
    }

    public function songRagasForSongIds(array $songIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $songIds), fn ($id) => $id > 0)));
        if (empty($ids)) {
            return [];
        }

        $rows = \DB::table('music_song_ragas as sr')
            ->join('music_ragas as rg', 'rg.id', '=', 'sr.raga_id')
            ->whereIn('sr.song_id', $ids)
            ->where('sr.status', self::STATUS_PUBLISH)
            ->where('rg.status', self::STATUS_PUBLISH)
            ->orderBy('sr.song_id')
            ->orderBy('sr.display_order')
            ->orderBy('sr.id')
            ->get([
                'sr.song_id',
                'sr.raga_id',
                'sr.association_type',
                'sr.display_order',
                'rg.raga_name_en',
                'rg.raga_name_ta',
            ]);

        $map = [];
        foreach ($rows as $row) {
            $songId = (int) $row->song_id;
            $map[$songId][] = [
                'id' => (int) $row->raga_id,
                'name_en' => (string) $row->raga_name_en,
                'name_ta' => $row->raga_name_ta,
                'association_type' => (string) ($row->association_type ?? ''),
                'display_order' => (int) ($row->display_order ?? 0),
            ];
        }

        return $map;
    }

    public function songPayload(object $row): array
    {
        $youtubeUrl = $this->normalizeYoutubeUrl($row->youtube_url ?? null, $row->youtube_video_id ?? null);
        $youtubeVideoId = $this->normalizeYoutubeVideoId($row->youtube_video_id ?? null, $youtubeUrl);

        $directorId = isset($row->music_director_id) ? (int) $row->music_director_id : 0;
        $directorNameEn = $row->director_name_en ?? null;
        $directorNameTa = $row->director_name_ta ?? null;

        return [
            'song_id' => (int) $row->song_id,
            'song_name_en' => $row->song_name_en !== null ? (string) $row->song_name_en : null,
            'song_name_ta' => $row->song_name_ta !== null ? (string) $row->song_name_ta : null,
            'movie_name_en' => $row->movie_name_en !== null ? (string) $row->movie_name_en : null,
            'movie_name_ta' => $row->movie_name_ta !== null ? (string) $row->movie_name_ta : null,
            'music_director_id' => $directorId > 0 ? $directorId : null,
            'music_director_name_en' => $directorNameEn !== null && $directorNameEn !== '' ? (string) $directorNameEn : null,
            'music_director_name_ta' => $directorNameTa !== null && $directorNameTa !== '' ? (string) $directorNameTa : null,
            'youtube_url' => $youtubeUrl,
            'youtube_video_id' => $youtubeVideoId,
            'has_youtube_link' => $youtubeUrl !== null && $youtubeVideoId !== null,
            'display_order' => (int) $row->rasi_song_display_order,
            'singer' => isset($row->singer) && $row->singer !== '' ? (string) $row->singer : null,
            'composer' => isset($row->composer) && $row->composer !== '' ? (string) $row->composer : null,
            'lyricist' => isset($row->lyricist) && $row->lyricist !== '' ? (string) $row->lyricist : null,
            'is_cinema' => (bool) ($row->is_cinema ?? false),
            'is_carnatic' => (bool) ($row->is_carnatic ?? false),
            'is_lyricist' => (bool) ($row->is_lyricist ?? false),
            'is_raaga_shades' => (bool) ($row->is_raaga_shades ?? false),
            'ragas' => array_values(is_array($row->ragas ?? null) ? $row->ragas : []),
        ];
    }

    public function normalizeYoutubeUrl(?string $url, ?string $videoId = null): ?string
    {
        $url = trim((string) $url);
        $id = $this->normalizeYoutubeVideoId($videoId, $url);

        if ($url !== '' && $this->isAllowedYoutubeUrl($url)) {
            return $url;
        }

        if ($id !== null) {
            return 'https://www.youtube.com/watch?v=' . $id;
        }

        return null;
    }

    public function normalizeYoutubeVideoId(?string $videoId, ?string $url = null): ?string
    {
        $videoId = trim((string) $videoId);
        if ($videoId !== '' && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $videoId)) {
            return $videoId;
        }

        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }

        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = preg_replace('/^www\./', '', $host);
        $path = (string) ($parts['path'] ?? '');

        if ($host === 'youtu.be') {
            $candidate = trim($path, '/');
            return preg_match('/^[A-Za-z0-9_-]{6,20}$/', $candidate) ? $candidate : null;
        }

        if (in_array($host, ['youtube.com', 'm.youtube.com', 'music.youtube.com'], true)) {
            parse_str((string) ($parts['query'] ?? ''), $query);
            $candidate = trim((string) ($query['v'] ?? ''));
            if (preg_match('/^[A-Za-z0-9_-]{6,20}$/', $candidate)) {
                return $candidate;
            }

            if (preg_match('#^/(embed|shorts|live)/([A-Za-z0-9_-]{6,20})#', $path, $m)) {
                return $m[2];
            }
        }

        return null;
    }

    private function isAllowedYoutubeUrl(string $url): bool
    {
        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = preg_replace('/^www\./', '', $host);

        if (!in_array($scheme, ['https', 'http'], true)) {
            return false;
        }

        return in_array($host, ['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'], true);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function boolSetting(array $map, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $map)) {
            return $default;
        }

        $value = strtolower(trim((string) $map[$key]));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    private function intSetting(array $map, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $map) || !is_numeric($map[$key])) {
            return $default;
        }

        return max($min, min($max, (int) $map[$key]));
    }
}
