<?php

namespace App\Http\Controllers;

use App\Models\MusicDirector;
use App\Models\MusicRaga;
use App\Models\MusicRasi;
use App\Models\MusicRasiRaga;
use App\Models\MusicRasiSong;
use App\Models\MusicSong;
use App\Models\MusicSongRaga;
use App\Services\MusicService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminMusicController extends Controller
{
    public function __construct(private readonly MusicService $musicService)
    {
    }

    public function dashboard(): JsonResponse
    {
        $songs = MusicSong::query()->get([
            'id', 'status', 'is_cinema', 'is_carnatic', 'is_lyricist', 'is_raaga_shades', 'youtube_url', 'youtube_video_id'
        ]);

        $total = $songs->count();
        $cinema = $songs->where('is_cinema', true)->count();
        $carnatic = $songs->where('is_carnatic', true)->count();
        $lyricist = $songs->where('is_lyricist', true)->count();
        $published = $songs->where('status', 'PUBLISH')->count();
        $unpublished = $songs->where('status', 'UNPUBLISH')->count();
        $raagaShades = $songs->where('is_raaga_shades', true)->count();
        $withoutYoutube = $songs->filter(function ($s) {
            $url = $this->musicService->normalizeYoutubeUrl($s->youtube_url, $s->youtube_video_id);
            $id = $this->musicService->normalizeYoutubeVideoId($s->youtube_video_id, $s->youtube_url);
            return !($url && $id);
        })->count();

        $rasis = MusicRasi::query()->orderBy('display_order')->orderBy('id')->get();
        $assignments = MusicRasiSong::query()
            ->select(['music_rasi_songs.rasi_id', 'music_rasi_songs.status as assignment_status', 'music_songs.status as song_status', 'music_songs.is_cinema', 'music_songs.is_carnatic', 'music_songs.is_lyricist'])
            ->join('music_songs', 'music_songs.id', '=', 'music_rasi_songs.song_id')
            ->get()
            ->groupBy('rasi_id');

        $rasiRows = $rasis->map(function (MusicRasi $rasi) use ($assignments) {
            $rows = $assignments->get($rasi->id, collect());
            $publishedCount = $rows->filter(fn ($r) => $r->assignment_status === 'PUBLISH' && $r->song_status === 'PUBLISH')->count();
            $unpublishedCount = $rows->count() - $publishedCount;
            return [
                'id' => (int) $rasi->id,
                'code' => $rasi->rasi_code,
                'name_en' => $rasi->rasi_name_en,
                'name_ta' => $rasi->rasi_name_ta,
                'zodiac_symbol' => $rasi->zodiac_symbol,
                'ruling_planet_en' => $rasi->ruling_planet_en,
                'ruling_planet_ta' => $rasi->ruling_planet_ta,
                'swaram_en' => $rasi->swaram_en,
                'swaram_ta' => $rasi->swaram_ta,
                'total_songs' => $rows->count(),
                'cinema' => $rows->where('is_cinema', true)->count(),
                'carnatic' => $rows->where('is_carnatic', true)->count(),
                'lyricist' => $rows->where('is_lyricist', true)->count(),
                'published' => $publishedCount,
                'unpublished' => $unpublishedCount,
                'collection_status' => $rows->count() > 0 ? 'Available' : 'Coming Soon',
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => [
                    'total_unique_songs' => $total,
                    'cinema_songs' => $cinema,
                    'carnatic_songs' => $carnatic,
                    'lyricist_songs' => $lyricist,
                    'published_songs' => $published,
                    'unpublished_songs' => $unpublished,
                    'raaga_shades_songs' => $raagaShades,
                    'songs_without_youtube_links' => $withoutYoutube,
                ],
                'rasis' => $rasiRows,
            ],
        ]);
    }

    public function filters(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'rasis' => MusicRasi::query()->orderBy('display_order')->orderBy('id')->get(['id','rasi_code','rasi_name_en','rasi_name_ta','zodiac_symbol']),
                'directors' => MusicDirector::query()->orderBy('display_order')->orderBy('director_name_en')->get(['id','director_name_en','director_name_ta','status']),
                'ragas' => MusicRaga::query()->orderBy('raga_name_en')->get(['id','raga_name_en','raga_name_ta','status']),
            ],
        ]);
    }

    public function songs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rasi_id' => ['nullable', 'integer', 'exists:music_rasis,id'],
            'category' => ['nullable', Rule::in(['all', 'cinema', 'carnatic', 'lyricist'])],
            'status' => ['nullable', Rule::in(['all', 'PUBLISH', 'UNPUBLISH'])],
            'director_id' => ['nullable', 'integer', 'exists:music_directors,id'],
            'raaga_shades' => ['nullable', Rule::in(['all', 'yes', 'no'])],
            'youtube' => ['nullable', Rule::in(['all', 'with', 'without'])],
            'search' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = MusicSong::query()->select('music_songs.*')->with([
            'director:id,director_name_en,director_name_ta',
            'rasiSongs.rasi:id,rasi_code,rasi_name_en,rasi_name_ta,zodiac_symbol,display_order',
            'songRagas.raga:id,raga_name_en,raga_name_ta',
        ]);

        $rasiId = isset($validated['rasi_id']) ? (int) $validated['rasi_id'] : 0;
        if ($rasiId > 0) {
            $query->whereHas('rasiSongs', fn (Builder $q) => $q->where('rasi_id', $rasiId));
        }
        $category = $validated['category'] ?? 'all';
        if ($category === 'cinema') $query->where('is_cinema', true);
        if ($category === 'carnatic') $query->where('is_carnatic', true);
        if ($category === 'lyricist') $query->where('is_lyricist', true);

        $status = $validated['status'] ?? 'all';
        if ($status !== 'all') $query->where('status', $status);

        $directorId = isset($validated['director_id']) ? (int) $validated['director_id'] : 0;
        if ($directorId > 0) $query->where('music_director_id', $directorId);

        $raagaShades = $validated['raaga_shades'] ?? 'all';
        if ($raagaShades === 'yes') $query->where('is_raaga_shades', true);
        if ($raagaShades === 'no') $query->where('is_raaga_shades', false);

        $youtube = $validated['youtube'] ?? 'all';
        if ($youtube === 'with') {
            $query->whereNotNull('youtube_video_id')->where('youtube_video_id', '!=', '');
        } elseif ($youtube === 'without') {
            $query->where(function (Builder $q) {
                $q->whereNull('youtube_video_id')->orWhere('youtube_video_id', '=', '');
            });
        }

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . $this->escapeLike($search) . '%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('music_songs.song_name_en', 'like', $like)
                    ->orWhere('music_songs.song_name_ta', 'like', $like)
                    ->orWhere('music_songs.movie_name_en', 'like', $like)
                    ->orWhere('music_songs.movie_name_ta', 'like', $like)
                    ->orWhere('music_songs.lyricist', 'like', $like)
                    ->orWhere('music_songs.composer', 'like', $like)
                    ->orWhere('music_songs.singer', 'like', $like)
                    ->orWhereHas('director', function (Builder $dq) use ($like) {
                        $dq->where('director_name_en', 'like', $like)->orWhere('director_name_ta', 'like', $like);
                    })
                    ->orWhereHas('songRagas.raga', function (Builder $rq) use ($like) {
                        $rq->where('raga_name_en', 'like', $like)->orWhere('raga_name_ta', 'like', $like);
                    });
            });
        }

        $query->orderByDesc('music_songs.id');
        $paginator = $query->paginate((int) ($validated['per_page'] ?? 20));
        $items = collect($paginator->items())->map(fn (MusicSong $song) => $this->songListPayload($song))->values();

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function showSong(MusicSong $song): JsonResponse
    {
        $song->load([
            'director:id,director_name_en,director_name_ta',
            'rasiSongs.rasi:id,rasi_code,rasi_name_en,rasi_name_ta,zodiac_symbol,display_order',
            'songRagas.raga:id,raga_name_en,raga_name_ta',
        ]);
        return response()->json(['success' => true, 'data' => $this->songDetailPayload($song)]);
    }

    public function updateSong(Request $request, MusicSong $song): JsonResponse
    {
        $validated = $request->validate([
            'song_name_en' => ['nullable', 'string', 'max:255'],
            'song_name_ta' => ['nullable', 'string', 'max:255'],
            'movie_name_en' => ['nullable', 'string', 'max:255'],
            'movie_name_ta' => ['nullable', 'string', 'max:255'],
            'music_director_id' => ['nullable', 'integer', 'exists:music_directors,id'],
            'composer' => ['nullable', 'string', 'max:255'],
            'lyricist' => ['nullable', 'string', 'max:255'],
            'singer' => ['nullable', 'string', 'max:255'],
            'release_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'description_en' => ['nullable', 'string'],
            'description_ta' => ['nullable', 'string'],
            'is_cinema' => ['required', 'boolean'],
            'is_carnatic' => ['required', 'boolean'],
            'is_lyricist' => ['required', 'boolean'],
            'is_raaga_shades' => ['required', 'boolean'],
            'youtube_url' => ['nullable', 'string', 'max:1000'],
            'status' => ['required', Rule::in(['PUBLISH', 'UNPUBLISH'])],
            'rasi_assignments' => ['required', 'array', 'min:1'],
            'rasi_assignments.*.rasi_id' => ['required', 'integer', 'exists:music_rasis,id'],
            'rasi_assignments.*.status' => ['required', Rule::in(['PUBLISH', 'UNPUBLISH'])],
            'rasi_assignments.*.display_order' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'raga_associations' => ['present', 'array'],
            'raga_associations.*.raga_id' => ['required', 'integer', 'exists:music_ragas,id'],
            'raga_associations.*.association_type' => ['required', Rule::in(['CONFIRMED', 'RECOMMENDED'])],
            'raga_associations.*.display_order' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'raga_associations.*.status' => ['required', Rule::in(['PUBLISH', 'UNPUBLISH'])],
            'confirm_global_impact' => ['nullable', 'boolean'],
        ]);

        $songNameEn = trim((string) ($validated['song_name_en'] ?? ''));
        $songNameTa = trim((string) ($validated['song_name_ta'] ?? ''));
        if ($songNameEn === '' && $songNameTa === '') {
            return $this->fail('At least one English or Tamil song name is required.');
        }
        if (!$validated['is_cinema'] && !$validated['is_carnatic'] && !$validated['is_lyricist']) {
            return $this->fail('Select at least one main category: Cinema, Carnatic, or Lyricist.');
        }

        $youtubeUrlInput = trim((string) ($validated['youtube_url'] ?? ''));
        $youtubeVideoId = null;
        $youtubeUrl = null;
        if ($youtubeUrlInput !== '') {
            $youtubeVideoId = $this->musicService->normalizeYoutubeVideoId(null, $youtubeUrlInput);
            $youtubeUrl = $this->musicService->normalizeYoutubeUrl($youtubeUrlInput, $youtubeVideoId);
            if (!$this->isValidYoutubeInput($youtubeUrlInput) || !$youtubeUrl || !$youtubeVideoId) {
                return $this->fail('Enter a valid supported YouTube URL, or leave it blank.');
            }
            $duplicate = MusicSong::query()->where('youtube_video_id', $youtubeVideoId)->where('id', '!=', $song->id)->first(['id', 'song_name_en', 'song_name_ta']);
            if ($duplicate) {
                return response()->json([
                    'success' => false,
                    'message' => 'This YouTube video is already used by another song.',
                    'duplicate_song' => [
                        'id' => (int) $duplicate->id,
                        'song_name_en' => $duplicate->song_name_en,
                        'song_name_ta' => $duplicate->song_name_ta,
                    ],
                ], 422);
            }
        }

        $assignments = collect($validated['rasi_assignments']);
        $rasiIds = $assignments->pluck('rasi_id')->map(fn ($v) => (int) $v);
        if ($rasiIds->count() !== $rasiIds->unique()->count()) {
            return $this->fail('Each Rasi can be assigned only once.');
        }

        $ragaRows = collect($validated['raga_associations']);
        $ragaKeys = $ragaRows->map(fn ($r) => ((int) $r['raga_id']) . '|' . $r['association_type']);
        if ($ragaKeys->count() !== $ragaKeys->unique()->count()) {
            return $this->fail('Duplicate raga association found. Use one row per raga and association type.');
        }

        $existingRasiIds = $song->rasiSongs()->pluck('rasi_id')->map(fn ($v) => (int) $v)->all();
        $newRasiIds = $rasiIds->map(fn ($v) => (int) $v)->all();
        $affectedOtherRasis = array_values(array_diff($existingRasiIds, $newRasiIds));
        $globalImpact = count($existingRasiIds) > 1 || !empty($affectedOtherRasis);
        $confirmGlobalImpact = (bool) ($validated['confirm_global_impact'] ?? false);
        if ($globalImpact && !$confirmGlobalImpact) {
            $affected = MusicRasi::query()->whereIn('id', $existingRasiIds)->orderBy('display_order')->get(['id', 'rasi_name_en', 'rasi_name_ta', 'rasi_code']);
            return response()->json([
                'success' => false,
                'requires_confirmation' => true,
                'message' => 'This song is linked to multiple Rasi collections. Please confirm before saving global changes.',
                'affected_rasis' => $affected->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->rasi_code, 'name_en' => $r->rasi_name_en, 'name_ta' => $r->rasi_name_ta])->values(),
            ], 409);
        }

        DB::transaction(function () use ($song, $validated, $songNameEn, $songNameTa, $youtubeUrl, $youtubeVideoId, $assignments, $ragaRows) {
            $song->fill([
                'song_name_en' => $songNameEn !== '' ? $songNameEn : null,
                'song_name_ta' => $songNameTa !== '' ? $songNameTa : null,
                'movie_name_en' => $this->nullIfEmpty($validated['movie_name_en'] ?? null),
                'movie_name_ta' => $this->nullIfEmpty($validated['movie_name_ta'] ?? null),
                'music_director_id' => !empty($validated['music_director_id']) ? (int) $validated['music_director_id'] : null,
                'composer' => $this->nullIfEmpty($validated['composer'] ?? null),
                'lyricist' => $this->nullIfEmpty($validated['lyricist'] ?? null),
                'singer' => $this->nullIfEmpty($validated['singer'] ?? null),
                'release_year' => !empty($validated['release_year']) ? (int) $validated['release_year'] : null,
                'description_en' => $this->nullIfEmpty($validated['description_en'] ?? null),
                'description_ta' => $this->nullIfEmpty($validated['description_ta'] ?? null),
                'is_cinema' => (bool) $validated['is_cinema'],
                'is_carnatic' => (bool) $validated['is_carnatic'],
                'is_lyricist' => (bool) $validated['is_lyricist'],
                'is_raaga_shades' => (bool) $validated['is_raaga_shades'],
                'youtube_url' => $youtubeUrl,
                'youtube_video_id' => $youtubeVideoId,
                'status' => $validated['status'],
            ]);
            $song->save();

            MusicRasiSong::query()->where('song_id', $song->id)->delete();
            foreach ($assignments as $a) {
                MusicRasiSong::query()->create([
                    'rasi_id' => (int) $a['rasi_id'],
                    'song_id' => $song->id,
                    'display_order' => (int) ($a['display_order'] ?? 0),
                    'status' => $a['status'],
                ]);
            }

            MusicSongRaga::query()->where('song_id', $song->id)->delete();
            foreach ($ragaRows as $r) {
                MusicSongRaga::query()->create([
                    'song_id' => $song->id,
                    'raga_id' => (int) $r['raga_id'],
                    'association_type' => $r['association_type'],
                    'display_order' => (int) ($r['display_order'] ?? 0),
                    'status' => $r['status'],
                ]);
            }
        });

        $song->refresh()->load([
            'director:id,director_name_en,director_name_ta',
            'rasiSongs.rasi:id,rasi_code,rasi_name_en,rasi_name_ta,zodiac_symbol,display_order',
            'songRagas.raga:id,raga_name_en,raga_name_ta',
        ]);

        return response()->json(['success' => true, 'message' => 'Song updated successfully.', 'data' => $this->songDetailPayload($song)]);
    }

    public function rasis(): JsonResponse
    {
        $rasis = MusicRasi::query()->with(['rasiRagas.raga:id,raga_name_en,raga_name_ta,status'])->orderBy('display_order')->orderBy('id')->get();
        return response()->json(['success' => true, 'data' => $rasis->map(fn (MusicRasi $r) => $this->rasiPayload($r))->values()]);
    }

    public function updateRasi(Request $request, MusicRasi $rasi): JsonResponse
    {
        $validated = $request->validate([
            'rasi_name_en' => ['required', 'string', 'max:100'],
            'rasi_name_ta' => ['required', 'string', 'max:100'],
            'swaram_en' => ['nullable', 'string', 'max:100'],
            'swaram_ta' => ['nullable', 'string', 'max:100'],
            'description_en' => ['nullable', 'string'],
            'description_ta' => ['nullable', 'string'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'status' => ['required', Rule::in(['PUBLISH', 'UNPUBLISH'])],
            'recommended_ragas' => ['present', 'array'],
            'recommended_ragas.*.raga_id' => ['required', 'integer', 'exists:music_ragas,id'],
            'recommended_ragas.*.display_order' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'recommended_ragas.*.status' => ['required', Rule::in(['PUBLISH', 'UNPUBLISH'])],
        ]);

        $ragaIds = collect($validated['recommended_ragas'])->pluck('raga_id')->map(fn ($v) => (int) $v);
        if ($ragaIds->count() !== $ragaIds->unique()->count()) {
            return $this->fail('Each recommended raga can be selected only once.');
        }

        DB::transaction(function () use ($rasi, $validated) {
            $rasi->fill([
                'rasi_name_en' => trim((string) $validated['rasi_name_en']),
                'rasi_name_ta' => trim((string) $validated['rasi_name_ta']),
                'swaram_en' => $this->nullIfEmpty($validated['swaram_en'] ?? null),
                'swaram_ta' => $this->nullIfEmpty($validated['swaram_ta'] ?? null),
                'description_en' => $this->nullIfEmpty($validated['description_en'] ?? null),
                'description_ta' => $this->nullIfEmpty($validated['description_ta'] ?? null),
                'display_order' => (int) ($validated['display_order'] ?? $rasi->display_order ?? 0),
                'status' => $validated['status'],
            ]);
            $rasi->save();

            MusicRasiRaga::query()->where('rasi_id', $rasi->id)->delete();
            foreach ($validated['recommended_ragas'] as $row) {
                MusicRasiRaga::query()->create([
                    'rasi_id' => $rasi->id,
                    'raga_id' => (int) $row['raga_id'],
                    'display_order' => (int) ($row['display_order'] ?? 0),
                    'status' => $row['status'],
                ]);
            }
        });

        return response()->json(['success' => true, 'message' => 'Rasi updated successfully.', 'data' => $this->rasiPayload($rasi->fresh(['rasiRagas.raga']))]);
    }

    public function ragas(): JsonResponse
    {
        $ragas = MusicRaga::query()->orderBy('raga_name_en')->get();
        $usage = MusicSongRaga::query()->select('raga_id', DB::raw('count(*) as song_count'))->groupBy('raga_id')->pluck('song_count', 'raga_id');
        $rasiUsage = MusicRasiRaga::query()->select('raga_id', DB::raw('count(*) as rasi_count'))->groupBy('raga_id')->pluck('rasi_count', 'raga_id');
        return response()->json(['success' => true, 'data' => $ragas->map(function (MusicRaga $r) use ($usage, $rasiUsage) {
            return [
                'id' => (int) $r->id,
                'raga_name_en' => $r->raga_name_en,
                'raga_name_ta' => $r->raga_name_ta,
                'description_en' => $r->description_en,
                'description_ta' => $r->description_ta,
                'arohanam' => $r->arohanam,
                'avarohanam' => $r->avarohanam,
                'status' => $r->status,
                'song_usage_count' => (int) ($usage[$r->id] ?? 0),
                'rasi_usage_count' => (int) ($rasiUsage[$r->id] ?? 0),
            ];
        })->values()]);
    }

    public function storeRaga(Request $request): JsonResponse
    {
        $validated = $this->validateRaga($request);
        $raga = MusicRaga::query()->create($validated);
        return response()->json(['success' => true, 'message' => 'Raga created successfully.', 'data' => $raga], 201);
    }

    public function updateRaga(Request $request, MusicRaga $raga): JsonResponse
    {
        $validated = $this->validateRaga($request, $raga->id);
        $raga->fill($validated);
        $raga->save();
        return response()->json(['success' => true, 'message' => 'Raga updated successfully.', 'data' => $raga]);
    }

    public function directors(): JsonResponse
    {
        $directors = MusicDirector::query()->orderBy('display_order')->orderBy('director_name_en')->get();
        $usage = MusicSong::query()->select('music_director_id', DB::raw('count(*) as song_count'))->whereNotNull('music_director_id')->groupBy('music_director_id')->pluck('song_count', 'music_director_id');
        return response()->json(['success' => true, 'data' => $directors->map(function (MusicDirector $d) use ($usage) {
            return [
                'id' => (int) $d->id,
                'director_name_en' => $d->director_name_en,
                'director_name_ta' => $d->director_name_ta,
                'description_en' => $d->description_en,
                'description_ta' => $d->description_ta,
                'image_url' => $d->image_url,
                'display_order' => (int) $d->display_order,
                'status' => $d->status,
                'song_usage_count' => (int) ($usage[$d->id] ?? 0),
            ];
        })->values()]);
    }

    public function storeDirector(Request $request): JsonResponse
    {
        $validated = $this->validateDirector($request);
        $director = MusicDirector::query()->create($validated);
        return response()->json(['success' => true, 'message' => 'Music director created successfully.', 'data' => $director], 201);
    }

    public function updateDirector(Request $request, MusicDirector $director): JsonResponse
    {
        $validated = $this->validateDirector($request, $director->id);
        $director->fill($validated);
        $director->save();
        return response()->json(['success' => true, 'message' => 'Music director updated successfully.', 'data' => $director]);
    }

    private function validateRaga(Request $request, ?int $ignoreId = null): array
    {
        $validated = $request->validate([
            'raga_name_en' => ['required', 'string', 'max:150', Rule::unique('music_ragas', 'raga_name_en')->ignore($ignoreId)],
            'raga_name_ta' => ['nullable', 'string', 'max:150'],
            'description_en' => ['nullable', 'string'],
            'description_ta' => ['nullable', 'string'],
            'arohanam' => ['nullable', 'string', 'max:255'],
            'avarohanam' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['PUBLISH', 'UNPUBLISH'])],
        ]);
        $validated['raga_name_en'] = trim((string) $validated['raga_name_en']);
        foreach (['raga_name_ta','arohanam','avarohanam','description_en','description_ta'] as $k) {
            $validated[$k] = $this->nullIfEmpty($validated[$k] ?? null);
        }
        return $validated;
    }

    private function validateDirector(Request $request, ?int $ignoreId = null): array
    {
        $validated = $request->validate([
            'director_name_en' => ['required', 'string', 'max:150', Rule::unique('music_directors', 'director_name_en')->ignore($ignoreId)],
            'director_name_ta' => ['nullable', 'string', 'max:150'],
            'description_en' => ['nullable', 'string'],
            'description_ta' => ['nullable', 'string'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'status' => ['required', Rule::in(['PUBLISH', 'UNPUBLISH'])],
        ]);
        $validated['director_name_en'] = trim((string) $validated['director_name_en']);
        foreach (['director_name_ta','image_url','description_en','description_ta'] as $k) {
            $validated[$k] = $this->nullIfEmpty($validated[$k] ?? null);
        }
        $validated['display_order'] = (int) ($validated['display_order'] ?? 0);
        return $validated;
    }

    private function songListPayload(MusicSong $song): array
    {
        $url = $this->musicService->normalizeYoutubeUrl($song->youtube_url, $song->youtube_video_id);
        $id = $this->musicService->normalizeYoutubeVideoId($song->youtube_video_id, $song->youtube_url);
        $rasis = $song->rasiSongs->map(fn ($rs) => $rs->rasi)->filter()->sortBy('display_order')->values();
        return [
            'id' => (int) $song->id,
            'song_name_en' => $song->song_name_en,
            'song_name_ta' => $song->song_name_ta,
            'movie_name_en' => $song->movie_name_en,
            'movie_name_ta' => $song->movie_name_ta,
            'music_director' => $song->director ? [
                'id' => (int) $song->director->id,
                'name_en' => $song->director->director_name_en,
                'name_ta' => $song->director->director_name_ta,
            ] : null,
            'composer' => $song->composer,
            'lyricist' => $song->lyricist,
            'singer' => $song->singer,
            'categories' => [
                'cinema' => (bool) $song->is_cinema,
                'carnatic' => (bool) $song->is_carnatic,
                'lyricist' => (bool) $song->is_lyricist,
                'raaga_shades' => (bool) $song->is_raaga_shades,
            ],
            'rasis' => $rasis->map(fn ($r) => [
                'id' => (int) $r->id,
                'code' => $r->rasi_code,
                'name_en' => $r->rasi_name_en,
                'name_ta' => $r->rasi_name_ta,
            ])->values(),
            'youtube_url' => $url,
            'youtube_video_id' => $id,
            'has_youtube_link' => (bool) ($url && $id),
            'status' => $song->status,
        ];
    }

    private function songDetailPayload(MusicSong $song): array
    {
        $base = $this->songListPayload($song);
        $base['release_year'] = $song->release_year ? (int) $song->release_year : null;
        $base['description_en'] = $song->description_en;
        $base['description_ta'] = $song->description_ta;
        $base['is_featured'] = (bool) $song->is_featured;
        $base['rasi_assignments'] = $song->rasiSongs->sortBy(fn ($rs) => [optional($rs->rasi)->display_order ?? 999, $rs->id])->values()->map(fn ($rs) => [
            'rasi_id' => (int) $rs->rasi_id,
            'rasi_code' => optional($rs->rasi)->rasi_code,
            'rasi_name_en' => optional($rs->rasi)->rasi_name_en,
            'rasi_name_ta' => optional($rs->rasi)->rasi_name_ta,
            'status' => $rs->status,
            'display_order' => (int) $rs->display_order,
        ])->values();
        $base['raga_associations'] = $song->songRagas->sortBy(fn ($sr) => [$sr->display_order, $sr->id])->values()->map(fn ($sr) => [
            'raga_id' => (int) $sr->raga_id,
            'raga_name_en' => optional($sr->raga)->raga_name_en,
            'raga_name_ta' => optional($sr->raga)->raga_name_ta,
            'association_type' => $sr->association_type,
            'status' => $sr->status,
            'display_order' => (int) $sr->display_order,
        ])->values();
        return $base;
    }

    private function rasiPayload(MusicRasi $rasi): array
    {
        $rasi->loadMissing(['rasiRagas.raga:id,raga_name_en,raga_name_ta,status']);
        $recommended = $rasi->rasiRagas->sortBy(fn ($rr) => [$rr->display_order, $rr->id])->values()->map(fn ($rr) => [
            'raga_id' => (int) $rr->raga_id,
            'raga_name_en' => optional($rr->raga)->raga_name_en,
            'raga_name_ta' => optional($rr->raga)->raga_name_ta,
            'display_order' => (int) $rr->display_order,
            'status' => $rr->status,
        ])->values();
        return [
            'id' => (int) $rasi->id,
            'code' => $rasi->rasi_code,
            'rasi_name_en' => $rasi->rasi_name_en,
            'rasi_name_ta' => $rasi->rasi_name_ta,
            'zodiac_symbol' => $rasi->zodiac_symbol,
            'ruling_planet_en' => $rasi->ruling_planet_en,
            'ruling_planet_ta' => $rasi->ruling_planet_ta,
            'swaram_en' => $rasi->swaram_en,
            'swaram_ta' => $rasi->swaram_ta,
            'description_en' => $rasi->description_en,
            'description_ta' => $rasi->description_ta,
            'display_order' => (int) $rasi->display_order,
            'status' => $rasi->status,
            'recommended_ragas' => $recommended,
        ];
    }

    private function isValidYoutubeInput(string $url): bool
    {
        $url = trim($url);
        if ($url === '') return false;
        $parts = @parse_url($url);
        if (!is_array($parts)) return false;
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(preg_replace('/^www\./', '', (string) ($parts['host'] ?? '')));
        if (!in_array($scheme, ['http', 'https'], true)) return false;
        if (!in_array($host, ['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'], true)) return false;
        $id = $this->musicService->normalizeYoutubeVideoId(null, $url);
        return $id !== null && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) === 1;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function nullIfEmpty($value): ?string
    {
        $v = trim((string) ($value ?? ''));
        return $v === '' ? null : $v;
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
