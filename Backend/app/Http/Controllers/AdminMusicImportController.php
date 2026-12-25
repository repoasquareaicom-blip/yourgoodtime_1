<?php

namespace App\Http\Controllers;

use App\Models\MusicDirector;
use App\Models\MusicRaga;
use App\Models\MusicRasi;
use App\Models\MusicRasiRaga;
use App\Models\MusicRasiSong;
use App\Models\MusicSong;
use App\Models\MusicSongRaga;
use App\Models\MusicUploadHistory;
use App\Services\MusicService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMusicImportController extends Controller
{
    private const PREVIEW_TTL_MINUTES = 30;

    private const CINEMA_HEADERS = ['S.No','Song Name English','Song Name Tamil','Movie Name English','Movie Name Tamil','Music Director English','Music Director Tamil','Recommended Ragas English','Recommended Ragas Tamil','YouTube URL','Raaga Shades'];
    private const CARNATIC_HEADERS = ['S.No','Krithi Name English','Krithi Name Tamil','Composer','Carnatic Vidwan','Raga English','Raga Tamil','YouTube URL'];
    private const LYRICIST_HEADERS = ['S.No','Song Name English','Song Name Tamil','Movie Name English','Movie Name Tamil','Lyricist','Music Director English','Music Director Tamil','Recommended Ragas English','Recommended Ragas Tamil','YouTube URL'];
    private const RASI_HEADERS = ['Rasi Code','Swaram English','Swaram Tamil','Recommended Ragas English','Recommended Ragas Tamil'];

    public function __construct(private readonly MusicService $musicService)
    {
    }

    public function template(Request $request)
    {
        $validated = $request->validate([
            'rasi_id' => ['required', 'integer', 'exists:music_rasis,id'],
        ]);
        $rasi = MusicRasi::query()->with(['rasiRagas.raga'])->findOrFail((int) $validated['rasi_id']);

        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        $rasiSheet = $spreadsheet->createSheet();
        $rasiSheet->setTitle('Rasi Details');
        $this->writeHeaderRow($rasiSheet, self::RASI_HEADERS);
        $recommended = $rasi->rasiRagas->sortBy(fn ($rr) => [$rr->display_order, $rr->id])->map(fn ($rr) => $rr->raga)->filter()->values();
        $rasiSheet->fromArray([[
            $rasi->rasi_code,
            $rasi->swaram_en ?? '',
            $rasi->swaram_ta ?? '',
            $recommended->pluck('raga_name_en')->filter()->implode('; '),
            $recommended->pluck('raga_name_ta')->filter()->implode('; '),
        ]], null, 'A2');
        $this->styleSheet($rasiSheet, count(self::RASI_HEADERS), 12);
        $rasiSheet->setCellValue('A5', 'Instructions: Keep Rasi Code unchanged. Use semicolon-separated recommended ragas in the same order for English/Tamil. Do not add dummy song rows.');

        $cinema = $spreadsheet->createSheet();
        $cinema->setTitle('Cinema');
        $this->writeHeaderRow($cinema, self::CINEMA_HEADERS);
        $this->styleSheet($cinema, count(self::CINEMA_HEADERS), 18);

        $carnatic = $spreadsheet->createSheet();
        $carnatic->setTitle('Carnatic');
        $this->writeHeaderRow($carnatic, self::CARNATIC_HEADERS);
        $this->styleSheet($carnatic, count(self::CARNATIC_HEADERS), 18);

        $lyricist = $spreadsheet->createSheet();
        $lyricist->setTitle('Lyricist');
        $this->writeHeaderRow($lyricist, self::LYRICIST_HEADERS);
        $this->styleSheet($lyricist, count(self::LYRICIST_HEADERS), 18);

        $spreadsheet->setActiveSheetIndex(0);
        $filename = 'YGT_Music_' . Str::of($rasi->rasi_name_en ?: $rasi->rasi_code)->replaceMatches('/[^A-Za-z0-9]+/', '_')->trim('_') . '_Template.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rasi_id' => ['nullable', 'integer', 'exists:music_rasis,id'],
            'status' => ['nullable', 'string', 'max:30'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = MusicUploadHistory::query()->with('rasi:id,rasi_code,rasi_name_en,rasi_name_ta')->orderByDesc('id');
        if (!empty($validated['rasi_id'])) $query->where('rasi_id', (int) $validated['rasi_id']);
        if (!empty($validated['status'])) $query->where('import_status', $validated['status']);
        if (!empty($validated['date_from'])) $query->whereDate('created_at', '>=', $validated['date_from']);
        if (!empty($validated['date_to'])) $query->whereDate('created_at', '<=', $validated['date_to']);

        $p = $query->paginate((int) ($validated['per_page'] ?? 20));
        return response()->json([
            'success' => true,
            'data' => collect($p->items())->map(fn ($h) => $this->historyPayload($h))->values(),
            'meta' => ['current_page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()],
        ]);
    }

    public function historyShow(MusicUploadHistory $upload): JsonResponse
    {
        $upload->load('rasi:id,rasi_code,rasi_name_en,rasi_name_ta');
        return response()->json(['success' => true, 'data' => $this->historyPayload($upload, true)]);
    }

    public function historyErrors(MusicUploadHistory $upload): StreamedResponse
    {
        $payload = $this->decodeJson($upload->error_details);
        $rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : (is_array($payload) ? $payload : []);
        $filename = 'music_import_errors_' . $upload->id . '.csv';
        return response()->streamDownload(function () use ($rows, $upload) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Upload ID', 'Rasi', 'Status', 'Row', 'Worksheet', 'Type', 'Message']);
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                fputcsv($out, [
                    $upload->id,
                    $upload->rasi?->rasi_name_en ?? $upload->rasi_id,
                    $upload->import_status,
                    $row['row_number'] ?? '',
                    $row['worksheet'] ?? '',
                    $row['status'] ?? ($row['type'] ?? ''),
                    $row['message'] ?? '',
                ]);
            }
            if (empty($rows) && !empty($upload->remarks)) {
                fputcsv($out, [$upload->id, $upload->rasi_id, $upload->import_status, '', '', 'info', $upload->remarks]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function validateUpload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rasi_id' => ['required', 'integer', 'exists:music_rasis,id'],
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
        ]);

        $rasi = MusicRasi::query()->with(['rasiRagas.raga'])->findOrFail((int) $validated['rasi_id']);
        $file = $request->file('file');
        $storedName = Str::uuid()->toString() . '.xlsx';
        $dir = 'private/music-imports';
        $path = $file->storeAs($dir, $storedName);

        try {
            $spreadsheet = IOFactory::load(Storage::path($path));
        } catch (\Throwable $e) {
            Storage::delete($path);
            return response()->json(['success' => false, 'message' => 'Unable to read the uploaded Excel workbook. Please use the downloaded template.'], 422);
        }

        $issues = [];
        $previewRows = [];
        $seenVideoIds = []; // video_id => [row refs]
        $newDirectors = [];
        $newRagas = [];
        $existingDirectors = MusicDirector::query()->get();
        $existingRagas = MusicRaga::query()->get();
        $songsByVideo = MusicSong::query()->whereNotNull('youtube_video_id')->where('youtube_video_id', '!=', '')->get()->keyBy('youtube_video_id');

        $requiredSheets = ['Rasi Details', 'Cinema', 'Carnatic', 'Lyricist'];
        foreach ($requiredSheets as $sheetName) {
            if ($spreadsheet->getSheetByName($sheetName) === null) {
                $issues[] = ['status' => 'Error', 'worksheet' => $sheetName, 'row_number' => '', 'message' => "Missing required worksheet: {$sheetName}."];
            }
        }
        if (!empty($issues)) {
            Storage::delete($path);
            return response()->json(['success' => false, 'message' => 'The uploaded workbook is not compatible with the selected template.', 'errors' => $issues], 422);
        }

        // Validate Rasi Details
        $rasiSheet = $spreadsheet->getSheetByName('Rasi Details');
        $rasiHeader = $this->readHeader($rasiSheet, count(self::RASI_HEADERS));
        if (!$this->headersMatch($rasiHeader, self::RASI_HEADERS)) {
            Storage::delete($path);
            return response()->json(['success' => false, 'message' => 'Rasi Details worksheet headers do not match the template.'], 422);
        }
        $rasiCode = trim((string) $rasiSheet->getCell('A2')->getCalculatedValue());
        if ($rasiCode === '' || strcasecmp($rasiCode, $rasi->rasi_code) !== 0) {
            Storage::delete($path);
            return response()->json(['success' => false, 'message' => 'The Rasi Code in the workbook does not match the selected Rasi.'], 422);
        }

        $rasiDetailsPreview = $this->previewRasiDetails($rasiSheet, $rasi, $existingRagas, $newRagas, $issues);

        $counts = ['cinema' => 0, 'carnatic' => 0, 'lyricist' => 0];
        $summary = [
            'total_rows' => 0,
            'cinema_records' => 0,
            'carnatic_records' => 0,
            'lyricist_records' => 0,
            'new_unique_songs' => 0,
            'existing_songs_to_associate' => 0,
            'duplicate_rows' => 0,
            'new_directors' => 0,
            'new_ragas' => 0,
            'missing_youtube_links' => 0,
            'warnings' => 0,
            'rejected_rows' => 0,
        ];

        $this->validateCinemaSheet($spreadsheet->getSheetByName('Cinema'), $rasi, $existingDirectors, $existingRagas, $songsByVideo, $seenVideoIds, $newDirectors, $newRagas, $previewRows, $summary);
        $this->validateCarnaticSheet($spreadsheet->getSheetByName('Carnatic'), $rasi, $existingRagas, $songsByVideo, $seenVideoIds, $newRagas, $previewRows, $summary);
        $this->validateLyricistSheet($spreadsheet->getSheetByName('Lyricist'), $rasi, $existingDirectors, $existingRagas, $songsByVideo, $seenVideoIds, $newDirectors, $newRagas, $previewRows, $summary);

        // mark duplicates / merge actions across worksheets by video id
        $videoGroups = [];
        foreach ($previewRows as $i => $row) {
            if (!empty($row['youtube_video_id'])) $videoGroups[$row['youtube_video_id']][] = $i;
        }
        foreach ($videoGroups as $vid => $indexes) {
            if (count($indexes) < 2) continue;
            // same song in cinema+lyricist can be merged if compatible; mark others
            $first = $indexes[0];
            $base = $previewRows[$first];
            $allSameCategoryPair = true;
            foreach ($indexes as $k => $idx) {
                if ($k === 0) continue;
                $other = $previewRows[$idx];
                $pair = [$base['worksheet'], $other['worksheet']];
                sort($pair);
                $canMerge = ($pair === ['Cinema', 'Lyricist']) && $this->isMergeCompatible($base, $other);
                if ($canMerge) {
                    $previewRows[$idx]['action'] = 'Merge with workbook record';
                    $previewRows[$idx]['status'] = 'Ready';
                    $previewRows[$idx]['message'] = trim(($previewRows[$idx]['message'] ? $previewRows[$idx]['message'].' ' : '') . 'Same video found in Cinema/Lyricist; will be imported as one song with combined categories.');
                    $previewRows[$first]['merged_categories'] = array_values(array_unique(array_merge($previewRows[$first]['merged_categories'] ?? [$previewRows[$first]['category_key']], [$other['category_key']])));
                } else {
                    $previewRows[$idx]['action'] = 'Duplicate / Skip';
                    $previewRows[$idx]['status'] = 'Error';
                    $previewRows[$idx]['message'] = trim(($previewRows[$idx]['message'] ? $previewRows[$idx]['message'].' ' : '') . 'Duplicate YouTube video in workbook conflicts or repeats; cannot auto-merge.');
                    $summary['duplicate_rows']++;
                    $summary['rejected_rows']++;
                }
            }
        }

        // recompute summary counts from final rows
        $summary['total_rows'] = count($previewRows);
        $summary['cinema_records'] = collect($previewRows)->where('worksheet', 'Cinema')->count();
        $summary['carnatic_records'] = collect($previewRows)->where('worksheet', 'Carnatic')->count();
        $summary['lyricist_records'] = collect($previewRows)->where('worksheet', 'Lyricist')->count();
        $summary['new_unique_songs'] = collect($previewRows)->where('action', 'Create new song')->whereIn('status', ['Ready','Warning'])->count();
        $summary['existing_songs_to_associate'] = collect($previewRows)->where('action', 'Associate existing song')->whereIn('status', ['Ready','Warning'])->count();
        $summary['duplicate_rows'] = collect($previewRows)->where('action', 'Duplicate / Skip')->count();
        $summary['missing_youtube_links'] = collect($previewRows)->filter(fn ($r) => empty($r['youtube_video_id']))->count();
        $summary['warnings'] = collect($previewRows)->where('status', 'Warning')->count();
        $summary['rejected_rows'] = collect($previewRows)->whereIn('status', ['Error','Conflict'])->count();
        $summary['new_directors'] = count($newDirectors);
        $summary['new_ragas'] = count($newRagas);

        $token = Str::random(48);
        $preview = [
            'token' => $token,
            'rasi_id' => $rasi->id,
            'rasi_code' => $rasi->rasi_code,
            'rasi_name_en' => $rasi->rasi_name_en,
            'admin_id' => optional($request->user())->id,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'created_at' => now()->toIso8601String(),
            'expires_at' => now()->addMinutes(self::PREVIEW_TTL_MINUTES)->toIso8601String(),
            'summary' => $summary,
            'rows' => $previewRows,
            'new_directors' => array_values($newDirectors),
            'new_ragas' => array_values($newRagas),
            'rasi_details' => $rasiDetailsPreview,
        ];
        Storage::put($dir . '/' . $token . '.json', json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token,
                'expires_at' => $preview['expires_at'],
                'rasi' => ['id' => $rasi->id, 'code' => $rasi->rasi_code, 'name_en' => $rasi->rasi_name_en, 'name_ta' => $rasi->rasi_name_ta],
                'summary' => $summary,
                'rows' => $previewRows,
                'new_directors' => array_values($newDirectors),
                'new_ragas' => array_values($newRagas),
                'rasi_details' => $rasiDetailsPreview,
                'can_confirm' => $summary['rejected_rows'] === 0 && collect($previewRows)->whereIn('action', ['Create new song','Associate existing song','Merge with workbook record'])->whereIn('status', ['Ready','Warning'])->count() > 0,
            ],
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:120'],
            'rasi_id' => ['required', 'integer', 'exists:music_rasis,id'],
            'publish_status' => ['nullable', Rule::in(['PUBLISH', 'UNPUBLISH'])],
            'confirm_warnings' => ['nullable', 'boolean'],
        ]);

        $dir = 'private/music-imports';
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $validated['token']);
        $previewPath = $dir . '/' . $token . '.json';
        if (!Storage::exists($previewPath)) {
            return response()->json(['success' => false, 'message' => 'Import preview expired or was not found. Please validate the workbook again.'], 422);
        }
        $preview = json_decode((string) Storage::get($previewPath), true);
        if (!is_array($preview)) {
            return response()->json(['success' => false, 'message' => 'Import preview is invalid. Please validate again.'], 422);
        }
        if ((int) ($preview['admin_id'] ?? 0) !== (int) optional($request->user())->id) {
            return response()->json(['success' => false, 'message' => 'This import preview does not belong to the current admin session.'], 403);
        }
        if ((int) ($preview['rasi_id'] ?? 0) !== (int) $validated['rasi_id']) {
            return response()->json(['success' => false, 'message' => 'The selected Rasi does not match the validated preview.'], 422);
        }
        if (!empty($preview['expires_at']) && Carbon::parse($preview['expires_at'])->isPast()) {
            Storage::delete([$previewPath, $preview['file_path'] ?? '']);
            return response()->json(['success' => false, 'message' => 'Import preview has expired. Please validate the workbook again.'], 422);
        }
        if (!empty($preview['consumed_at'])) {
            return response()->json(['success' => false, 'message' => 'This import preview was already confirmed.'], 422);
        }

        $rows = is_array($preview['rows'] ?? null) ? $preview['rows'] : [];
        $hasBlocking = collect($rows)->contains(fn ($r) => in_array($r['status'] ?? '', ['Error', 'Conflict'], true));
        if ($hasBlocking) {
            return response()->json(['success' => false, 'message' => 'Blocking validation errors must be corrected before import.'], 422);
        }
        $hasWarnings = collect($rows)->contains(fn ($r) => ($r['status'] ?? '') === 'Warning');
        if ($hasWarnings && !$request->boolean('confirm_warnings')) {
            return response()->json(['success' => false, 'message' => 'Please confirm warnings before importing.'], 422);
        }

        $rasi = MusicRasi::query()->findOrFail((int) $validated['rasi_id']);
        $publishStatus = $validated['publish_status'] ?? 'PUBLISH';
        $adminName = optional($request->user())->name ?: ('Admin#' . optional($request->user())->id);

        $result = DB::transaction(function () use ($preview, $rows, $rasi, $publishStatus, $adminName, $request) {
            // lock preview file by re-reading inside transaction context via cache-like DB row creation guard
            $existing = MusicUploadHistory::query()->where('remarks', 'preview_token:' . $preview['token'])->first();
            if ($existing) {
                throw new \RuntimeException('This import preview was already confirmed.');
            }

            $history = MusicUploadHistory::query()->create([
                'rasi_id' => $rasi->id,
                'file_name' => mb_substr((string) ($preview['original_name'] ?? 'music_import.xlsx'), 0, 255),
                'import_mode' => 'APPEND',
                'cinema_records' => (int) ($preview['summary']['cinema_records'] ?? 0),
                'carnatic_records' => (int) ($preview['summary']['carnatic_records'] ?? 0),
                'lyricist_records' => (int) ($preview['summary']['lyricist_records'] ?? 0),
                'total_records' => (int) ($preview['summary']['total_rows'] ?? 0),
                'inserted_records' => 0,
                'updated_records' => 0,
                'duplicate_records' => 0,
                'rejected_records' => 0,
                'import_status' => 'PROCESSING',
                'uploaded_by' => $adminName,
                'error_details' => null,
                'remarks' => 'preview_token:' . $preview['token'],
            ]);

            $inserted = 0; $associated = 0; $duplicates = 0; $rejected = 0; $errors = [];

            // Create new masters first (only those present in preview)
            $directorMap = []; // normalized name => id
            foreach (MusicDirector::query()->get(['id','director_name_en','director_name_ta']) as $d) {
                foreach ([$d->director_name_en, $d->director_name_ta] as $name) {
                    $k = $this->normName($name);
                    if ($k !== '') $directorMap[$k] = $d->id;
                }
            }
            foreach (($preview['new_directors'] ?? []) as $nd) {
                $nameEn = trim((string) ($nd['director_name_en'] ?? ''));
                if ($nameEn === '') continue;
                $key = $this->normName($nameEn);
                if ($key !== '' && isset($directorMap[$key])) continue;
                $d = MusicDirector::query()->create([
                    'director_name_en' => $nameEn,
                    'director_name_ta' => $this->nullIfEmpty($nd['director_name_ta'] ?? null),
                    'display_order' => 0,
                    'status' => 'PUBLISH',
                ]);
                $directorMap[$key] = $d->id;
                $taKey = $this->normName($nd['director_name_ta'] ?? null);
                if ($taKey !== '') $directorMap[$taKey] = $d->id;
            }

            $ragaMap = [];
            foreach (MusicRaga::query()->get(['id','raga_name_en','raga_name_ta']) as $rg) {
                foreach ([$rg->raga_name_en, $rg->raga_name_ta] as $name) {
                    $k = $this->normName($name);
                    if ($k !== '') $ragaMap[$k] = $rg->id;
                }
            }
            foreach (($preview['new_ragas'] ?? []) as $nr) {
                $nameEn = trim((string) ($nr['raga_name_en'] ?? ''));
                if ($nameEn === '') continue;
                $key = $this->normName($nameEn);
                if ($key !== '' && isset($ragaMap[$key])) continue;
                $rg = MusicRaga::query()->create([
                    'raga_name_en' => $nameEn,
                    'raga_name_ta' => $this->nullIfEmpty($nr['raga_name_ta'] ?? null),
                    'status' => 'PUBLISH',
                ]);
                $ragaMap[$key] = $rg->id;
                $taKey = $this->normName($nr['raga_name_ta'] ?? null);
                if ($taKey !== '') $ragaMap[$taKey] = $rg->id;
            }

            // Apply Rasi details safely (fill missing only, no overwrite conflicts)
            $rasiDetails = $preview['rasi_details'] ?? [];
            $rasiUpdates = [];
            if (!empty($rasiDetails['fill_swaram_en'])) $rasiUpdates['swaram_en'] = $rasiDetails['fill_swaram_en'];
            if (!empty($rasiDetails['fill_swaram_ta'])) $rasiUpdates['swaram_ta'] = $rasiDetails['fill_swaram_ta'];
            if (!empty($rasiUpdates)) {
                $rasi->fill($rasiUpdates);
                $rasi->save();
            }
            foreach (($rasiDetails['new_recommended_ragas'] ?? []) as $rr) {
                $ragaId = $this->resolveRagaId($rr['raga_name_en'] ?? null, $rr['raga_name_ta'] ?? null, $ragaMap);
                if (!$ragaId) continue;
                $exists = MusicRasiRaga::query()->where('rasi_id', $rasi->id)->where('raga_id', $ragaId)->exists();
                if ($exists) continue;
                $max = (int) MusicRasiRaga::query()->where('rasi_id', $rasi->id)->max('display_order');
                MusicRasiRaga::query()->create(['rasi_id' => $rasi->id, 'raga_id' => $ragaId, 'display_order' => $max + 1, 'status' => 'PUBLISH']);
            }

            $maxDisplay = (int) MusicRasiSong::query()->where('rasi_id', $rasi->id)->max('display_order');
            $processedVideo = [];

            foreach ($rows as $row) {
                $status = $row['status'] ?? '';
                $action = $row['action'] ?? '';
                if (in_array($status, ['Error','Conflict'], true) || $action === 'Duplicate / Skip') {
                    $rejected++;
                    continue;
                }
                if (!in_array($action, ['Create new song', 'Associate existing song'], true)) {
                    // Merge rows are handled by their primary row
                    continue;
                }

                $videoId = $this->nullIfEmpty($row['youtube_video_id'] ?? null);
                if ($videoId && isset($processedVideo[$videoId])) {
                    continue;
                }

                try {
                    if ($action === 'Associate existing song') {
                        $songId = (int) ($row['existing_song_id'] ?? 0);
                        $song = $songId > 0 ? MusicSong::query()->find($songId) : null;
                        if (!$song) {
                            $rejected++; $errors[] = ['row_number' => $row['row_number'] ?? '', 'worksheet' => $row['worksheet'] ?? '', 'status' => 'Error', 'message' => 'Existing song not found during import.'];
                            continue;
                        }
                        $exists = MusicRasiSong::query()->where('rasi_id', $rasi->id)->where('song_id', $song->id)->exists();
                        if ($exists) { $duplicates++; continue; }
                        $maxDisplay++;
                        MusicRasiSong::query()->create(['rasi_id' => $rasi->id, 'song_id' => $song->id, 'display_order' => $maxDisplay, 'status' => $publishStatus]);
                        $associated++;
                        if ($videoId) $processedVideo[$videoId] = true;
                        continue;
                    }

                    // Create new song
                    $directorId = $this->resolveDirectorId($row['music_director_name_en'] ?? null, $row['music_director_name_ta'] ?? null, $directorMap);
                    $song = MusicSong::query()->create([
                        'music_director_id' => $directorId,
                        'song_name_en' => $this->nullIfEmpty($row['song_name_en'] ?? null),
                        'song_name_ta' => $this->nullIfEmpty($row['song_name_ta'] ?? null),
                        'movie_name_en' => $this->nullIfEmpty($row['movie_name_en'] ?? null),
                        'movie_name_ta' => $this->nullIfEmpty($row['movie_name_ta'] ?? null),
                        'youtube_url' => $this->nullIfEmpty($row['youtube_url'] ?? null),
                        'youtube_video_id' => $videoId,
                        'singer' => $this->nullIfEmpty($row['singer'] ?? null),
                        'lyricist' => $this->nullIfEmpty($row['lyricist'] ?? null),
                        'composer' => $this->nullIfEmpty($row['composer'] ?? null),
                        'release_year' => !empty($row['release_year']) ? (int) $row['release_year'] : null,
                        'description_en' => null,
                        'description_ta' => null,
                        'is_featured' => false,
                        'status' => $publishStatus,
                        'is_cinema' => !empty($row['is_cinema']),
                        'is_carnatic' => !empty($row['is_carnatic']),
                        'is_lyricist' => !empty($row['is_lyricist']),
                        'is_raaga_shades' => !empty($row['is_raaga_shades']),
                    ]);
                    $maxDisplay++;
                    MusicRasiSong::query()->create(['rasi_id' => $rasi->id, 'song_id' => $song->id, 'display_order' => $maxDisplay, 'status' => $publishStatus]);

                    foreach (($row['song_ragas'] ?? []) as $sr) {
                        $ragaId = $this->resolveRagaId($sr['raga_name_en'] ?? null, $sr['raga_name_ta'] ?? null, $ragaMap);
                        if (!$ragaId) continue;
                        $exists = MusicSongRaga::query()->where('song_id', $song->id)->where('raga_id', $ragaId)->where('association_type', $sr['association_type'])->exists();
                        if ($exists) continue;
                        MusicSongRaga::query()->create([
                            'song_id' => $song->id,
                            'raga_id' => $ragaId,
                            'association_type' => $sr['association_type'],
                            'display_order' => (int) ($sr['display_order'] ?? 0),
                            'status' => 'PUBLISH',
                        ]);
                    }

                    $inserted++;
                    if ($videoId) $processedVideo[$videoId] = true;
                } catch (\Throwable $e) {
                    $rejected++;
                    $errors[] = ['row_number' => $row['row_number'] ?? '', 'worksheet' => $row['worksheet'] ?? '', 'status' => 'Error', 'message' => 'Row could not be imported due to a validation or database conflict.'];
                }
            }

            $history->fill([
                'inserted_records' => $inserted,
                'updated_records' => $associated,
                'duplicate_records' => $duplicates,
                'rejected_records' => $rejected,
                'import_status' => $rejected > 0 && ($inserted + $associated) === 0 ? 'FAILED' : 'COMPLETED',
                'error_details' => !empty($errors) ? json_encode(['rows' => $errors], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'remarks' => 'Imported via admin Excel import. preview_token:' . $preview['token'],
            ]);
            $history->save();

            return $history;
        });

        // mark preview consumed and cleanup
        $preview['consumed_at'] = now()->toIso8601String();
        $preview['history_id'] = $result->id;
        Storage::put($previewPath, json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (!empty($preview['file_path'])) Storage::delete($preview['file_path']);

        $result->load('rasi:id,rasi_code,rasi_name_en,rasi_name_ta');
        return response()->json([
            'success' => true,
            'message' => 'Music import completed.',
            'data' => $this->historyPayload($result, true),
        ]);
    }

    private function validateCinemaSheet($sheet, MusicRasi $rasi, $existingDirectors, $existingRagas, $songsByVideo, array &$seenVideoIds, array &$newDirectors, array &$newRagas, array &$previewRows, array &$summary): void
    {
        $header = $this->readHeader($sheet, count(self::CINEMA_HEADERS));
        if (!$this->headersMatch($header, self::CINEMA_HEADERS)) {
            $previewRows[] = $this->rowError('Cinema', '', 'Workbook headers do not match the Cinema template.');
            $summary['rejected_rows']++; return;
        }
        $max = $sheet->getHighestRow();
        for ($row = 2; $row <= $max; $row++) {
            $values = $this->readRow($sheet, $row, count(self::CINEMA_HEADERS));
            if ($this->isEmptyRow($values)) continue;
            [$songNameEn,$songNameTa,$movieEn,$movieTa,$directorEn,$directorTa,$ragasEn,$ragasTa,$youtubeUrl,$raagaShades] = [$values[1],$values[2],$values[3],$values[4],$values[5],$values[6],$values[7],$values[8],$values[9],$values[10]];
            $issues = [];
            if (trim($songNameEn)==='' && trim($songNameTa)==='') $issues[] = 'Song name (English or Tamil) is required.';
            $yt = $this->validateYoutube($youtubeUrl, $issues);
            $director = $this->resolveOrCollectDirector($directorEn, $directorTa, $existingDirectors, $newDirectors, $issues, 'Cinema', $row);
            $songRagas = $this->parseRagaPairs($ragasEn, $ragasTa, 'RECOMMENDED', $existingRagas, $newRagas, $issues, 'Cinema', $row, false);
            $shade = $this->parseBool($raagaShades, 'Raaga Shades', $issues, false);
            $this->pushSongRow($previewRows, $summary, 'Cinema', 'cinema', $row, [
                'song_name_en'=>$songNameEn,'song_name_ta'=>$songNameTa,'movie_name_en'=>$movieEn,'movie_name_ta'=>$movieTa,
                'music_director_name_en'=>$directorEn,'music_director_name_ta'=>$directorTa,'music_director_id'=>$director['id'] ?? null,
                'composer'=>null,'lyricist'=>null,'singer'=>null,
                'youtube_url'=>$yt['url'],'youtube_video_id'=>$yt['id'],
                'is_cinema'=>true,'is_carnatic'=>false,'is_lyricist'=>false,'is_raaga_shades'=>$shade,
                'song_ragas'=>$songRagas,
            ], $issues, $songsByVideo, $rasi, $seenVideoIds);
        }
    }

    private function validateCarnaticSheet($sheet, MusicRasi $rasi, $existingRagas, $songsByVideo, array &$seenVideoIds, array &$newRagas, array &$previewRows, array &$summary): void
    {
        $header = $this->readHeader($sheet, count(self::CARNATIC_HEADERS));
        if (!$this->headersMatch($header, self::CARNATIC_HEADERS)) {
            $previewRows[] = $this->rowError('Carnatic', '', 'Workbook headers do not match the Carnatic template.');
            $summary['rejected_rows']++; return;
        }
        $max = $sheet->getHighestRow();
        for ($row = 2; $row <= $max; $row++) {
            $values = $this->readRow($sheet, $row, count(self::CARNATIC_HEADERS));
            if ($this->isEmptyRow($values)) continue;
            [$nameEn,$nameTa,$composer,$vidwan,$ragaEn,$ragaTa,$youtubeUrl] = [$values[1],$values[2],$values[3],$values[4],$values[5],$values[6],$values[7]];
            $issues = [];
            if (trim($nameEn)==='' && trim($nameTa)==='') $issues[] = 'Krithi name (English or Tamil) is required.';
            $yt = $this->validateYoutube($youtubeUrl, $issues);
            $songRagas = $this->parseRagaPairs($ragaEn, $ragaTa, 'CONFIRMED', $existingRagas, $newRagas, $issues, 'Carnatic', $row, true);
            $this->pushSongRow($previewRows, $summary, 'Carnatic', 'carnatic', $row, [
                'song_name_en'=>$nameEn,'song_name_ta'=>$nameTa,'movie_name_en'=>null,'movie_name_ta'=>null,
                'music_director_name_en'=>null,'music_director_name_ta'=>null,'music_director_id'=>null,
                'composer'=>$composer,'lyricist'=>null,'singer'=>$vidwan,
                'youtube_url'=>$yt['url'],'youtube_video_id'=>$yt['id'],
                'is_cinema'=>false,'is_carnatic'=>true,'is_lyricist'=>false,'is_raaga_shades'=>false,
                'song_ragas'=>$songRagas,
            ], $issues, $songsByVideo, $rasi, $seenVideoIds);
        }
    }

    private function validateLyricistSheet($sheet, MusicRasi $rasi, $existingDirectors, $existingRagas, $songsByVideo, array &$seenVideoIds, array &$newDirectors, array &$newRagas, array &$previewRows, array &$summary): void
    {
        $header = $this->readHeader($sheet, count(self::LYRICIST_HEADERS));
        if (!$this->headersMatch($header, self::LYRICIST_HEADERS)) {
            $previewRows[] = $this->rowError('Lyricist', '', 'Workbook headers do not match the Lyricist template.');
            $summary['rejected_rows']++; return;
        }
        $max = $sheet->getHighestRow();
        for ($row = 2; $row <= $max; $row++) {
            $values = $this->readRow($sheet, $row, count(self::LYRICIST_HEADERS));
            if ($this->isEmptyRow($values)) continue;
            [$songNameEn,$songNameTa,$movieEn,$movieTa,$lyricist,$directorEn,$directorTa,$ragasEn,$ragasTa,$youtubeUrl] = [$values[1],$values[2],$values[3],$values[4],$values[5],$values[6],$values[7],$values[8],$values[9],$values[10]];
            $issues = [];
            if (trim($songNameEn)==='' && trim($songNameTa)==='') $issues[] = 'Song name (English or Tamil) is required.';
            $yt = $this->validateYoutube($youtubeUrl, $issues);
            $director = $this->resolveOrCollectDirector($directorEn, $directorTa, $existingDirectors, $newDirectors, $issues, 'Lyricist', $row);
            $songRagas = $this->parseRagaPairs($ragasEn, $ragasTa, 'RECOMMENDED', $existingRagas, $newRagas, $issues, 'Lyricist', $row, false);
            $this->pushSongRow($previewRows, $summary, 'Lyricist', 'lyricist', $row, [
                'song_name_en'=>$songNameEn,'song_name_ta'=>$songNameTa,'movie_name_en'=>$movieEn,'movie_name_ta'=>$movieTa,
                'music_director_name_en'=>$directorEn,'music_director_name_ta'=>$directorTa,'music_director_id'=>$director['id'] ?? null,
                'composer'=>null,'lyricist'=>$lyricist,'singer'=>null,
                'youtube_url'=>$yt['url'],'youtube_video_id'=>$yt['id'],
                'is_cinema'=>false,'is_carnatic'=>false,'is_lyricist'=>true,'is_raaga_shades'=>false,
                'song_ragas'=>$songRagas,
            ], $issues, $songsByVideo, $rasi, $seenVideoIds);
        }
    }

    private function pushSongRow(array &$previewRows, array &$summary, string $worksheet, string $categoryKey, int $rowNumber, array $data, array $issues, $songsByVideo, MusicRasi $rasi, array &$seenVideoIds): void
    {
        $status = 'Ready';
        $action = 'Create new song';
        $message = implode(' ', $issues);
        $existingSongId = null;
        $blocking = false;

        foreach ($issues as $issue) {
            if (str_contains(strtolower($issue), 'required') || str_contains(strtolower($issue), 'invalid') || str_contains(strtolower($issue), 'conflict') || str_contains(strtolower($issue), 'duplicate youtube video id in workbook')) {
                $blocking = true;
            }
        }
        if ($blocking) $status = 'Error';
        elseif (!empty($issues)) $status = 'Warning';

        $videoId = $data['youtube_video_id'] ?? null;
        if ($videoId) {
            if (isset($seenVideoIds[$videoId])) {
                // handled later for merge/conflict
            }
            $seenVideoIds[$videoId] = $seenVideoIds[$videoId] ?? [];
            $seenVideoIds[$videoId][] = ['worksheet'=>$worksheet,'row'=>$rowNumber];

            $existing = $songsByVideo[$videoId] ?? null;
            if ($existing) {
                $existingSongId = (int) $existing->id;
                $alreadyLinked = MusicRasiSong::query()->where('rasi_id', $rasi->id)->where('song_id', $existing->id)->exists();
                $conflicts = $this->existingSongConflicts($existing, $data);
                if ($alreadyLinked) {
                    $action = 'Duplicate / Skip';
                    $status = 'Error';
                    $message = trim($message . ' This recording is already assigned to the selected Rasi.');
                } elseif (!empty($conflicts)) {
                    $action = 'Associate existing song';
                    $status = 'Conflict';
                    $message = trim($message . ' Existing song #' . $existing->id . ' matches by YouTube video but has conflicting metadata/category details: ' . implode('; ', $conflicts) . '. Use Manage Songs to resolve.');
                } else {
                    $action = 'Associate existing song';
                    if ($status !== 'Error') $status = empty($issues) ? 'Ready' : 'Warning';
                    $message = trim($message . ' Existing song #' . $existing->id . ' will be associated to this Rasi (no metadata overwrite).');
                }
            }
        } else {
            // no video id: conservative matching
            $candidate = $this->findConservativeExistingMatch($data);
            if ($candidate) {
                $action = 'Duplicate / Skip';
                $status = 'Conflict';
                $message = trim($message . ' Possible existing song match without YouTube ID (Song #' . $candidate->id . '). Automatic merge is not allowed; review manually.');
                $existingSongId = (int) $candidate->id;
            } else {
                if ($status !== 'Error') {
                    $status = $status === 'Warning' ? 'Warning' : 'Warning';
                    $message = trim($message . ' No YouTube link provided; song will import without a playable link.');
                }
            }
        }

        $previewRows[] = array_merge($data, [
            'worksheet' => $worksheet,
            'category_key' => $categoryKey,
            'row_number' => $rowNumber,
            'action' => $action,
            'status' => $status,
            'message' => $message,
            'existing_song_id' => $existingSongId,
        ]);
    }

    private function existingSongConflicts(MusicSong $existing, array $data): array
    {
        $conflicts = [];
        $checks = [
            'song_name_en' => ['Song name English', $existing->song_name_en, $data['song_name_en'] ?? null],
            'song_name_ta' => ['Song name Tamil', $existing->song_name_ta, $data['song_name_ta'] ?? null],
            'movie_name_en' => ['Movie English', $existing->movie_name_en, $data['movie_name_en'] ?? null],
            'movie_name_ta' => ['Movie Tamil', $existing->movie_name_ta, $data['movie_name_ta'] ?? null],
            'lyricist' => ['Lyricist', $existing->lyricist, $data['lyricist'] ?? null],
            'composer' => ['Composer', $existing->composer, $data['composer'] ?? null],
            'singer' => ['Singer/Vidwan', $existing->singer, $data['singer'] ?? null],
        ];
        foreach ($checks as [$label, $old, $new]) {
            $oldN = $this->normName($old);
            $newN = $this->normName($new);
            if ($oldN !== '' && $newN !== '' && $oldN !== $newN) $conflicts[] = $label;
        }
        // category conflicts on shared song: if existing is already used by another rasi and import would change global category flags
        $shared = MusicRasiSong::query()->where('song_id', $existing->id)->exists();
        if ($shared) {
            foreach (['is_cinema','is_carnatic','is_lyricist'] as $flag) {
                if (!empty($data[$flag]) && !$existing->{$flag}) $conflicts[] = 'Category flag ' . $flag . ' would change globally';
            }
            if (!empty($data['is_raaga_shades']) && !$existing->is_raaga_shades) $conflicts[] = 'Raaga Shades would change globally';
            // raga conflicts are possible too; be conservative
            $existingRagaKeys = MusicSongRaga::query()->where('song_id', $existing->id)->get()->map(fn ($r) => $r->raga_id . '|' . $r->association_type)->unique();
            foreach (($data['song_ragas'] ?? []) as $sr) {
                // can't resolve id here; if name provided and existing has no ragas at all allow? skip complex resolution
            }
        }
        return $conflicts;
    }

    private function findConservativeExistingMatch(array $data): ?MusicSong
    {
        $nameEn = $this->normName($data['song_name_en'] ?? null);
        $nameTa = $this->normName($data['song_name_ta'] ?? null);
        if ($nameEn === '' && $nameTa === '') return null;
        $query = MusicSong::query();
        $query->where(function ($q) use ($nameEn, $nameTa) {
            if ($nameEn !== '') $q->orWhereRaw('LOWER(TRIM(song_name_en)) = ?', [mb_strtolower(trim((string)$data['song_name_en']))]);
            if ($nameTa !== '') $q->orWhereRaw('LOWER(TRIM(song_name_ta)) = ?', [mb_strtolower(trim((string)$data['song_name_ta']))]);
        });
        $candidates = $query->limit(10)->get();
        foreach ($candidates as $c) {
            $movieMatch = $this->normName($c->movie_name_en) !== '' && $this->normName($c->movie_name_en) === $this->normName($data['movie_name_en'] ?? null);
            $movieTaMatch = $this->normName($c->movie_name_ta) !== '' && $this->normName($c->movie_name_ta) === $this->normName($data['movie_name_ta'] ?? null);
            $composerMatch = $this->normName($c->composer) !== '' && $this->normName($c->composer) === $this->normName($data['composer'] ?? null);
            $singerMatch = $this->normName($c->singer) !== '' && $this->normName($c->singer) === $this->normName($data['singer'] ?? null);
            if ($movieMatch || $movieTaMatch || $composerMatch || $singerMatch) return $c;
        }
        return null;
    }

    private function isMergeCompatible(array $a, array $b): bool
    {
        $fields = ['song_name_en','song_name_ta','movie_name_en','movie_name_ta','music_director_name_en','music_director_name_ta','lyricist','composer','singer','youtube_video_id'];
        foreach ($fields as $f) {
            $av = $this->normName($a[$f] ?? null); $bv = $this->normName($b[$f] ?? null);
            if ($av !== '' && $bv !== '' && $av !== $bv) return false;
        }
        return true;
    }

    private function previewRasiDetails($sheet, MusicRasi $rasi, $existingRagas, array &$newRagas, array &$issues): array
    {
        $swaramEn = trim((string) $sheet->getCell('B2')->getCalculatedValue());
        $swaramTa = trim((string) $sheet->getCell('C2')->getCalculatedValue());
        $ragasEn = (string) $sheet->getCell('D2')->getCalculatedValue();
        $ragasTa = (string) $sheet->getCell('E2')->getCalculatedValue();
        $preview = ['conflicts' => [], 'new_recommended_ragas' => [], 'fill_swaram_en' => null, 'fill_swaram_ta' => null];

        if ($swaramEn !== '') {
            if ($this->nullIfEmpty($rasi->swaram_en) === null) $preview['fill_swaram_en'] = $swaramEn;
            elseif ($this->normName($rasi->swaram_en) !== $this->normName($swaramEn)) $preview['conflicts'][] = 'Swaram English conflicts with existing Rasi master value.';
        }
        if ($swaramTa !== '') {
            if ($this->nullIfEmpty($rasi->swaram_ta) === null) $preview['fill_swaram_ta'] = $swaramTa;
            elseif ($this->normName($rasi->swaram_ta) !== $this->normName($swaramTa)) $preview['conflicts'][] = 'Swaram Tamil conflicts with existing Rasi master value.';
        }

        $enList = $this->splitSemicolon($ragasEn);
        $taList = $this->splitSemicolon($ragasTa);
        foreach ($enList as $i => $en) {
            $ta = $taList[$i] ?? null;
            $match = $this->findRaga($en, $ta, $existingRagas);
            if ($match) {
                $exists = MusicRasiRaga::query()->where('rasi_id', $rasi->id)->where('raga_id', $match->id)->exists();
                if (!$exists) $preview['new_recommended_ragas'][] = ['raga_name_en' => $match->raga_name_en, 'raga_name_ta' => $match->raga_name_ta, 'existing' => true];
            } else {
                $key = $this->normName($en);
                if ($key !== '' && !isset($newRagas[$key])) {
                    $newRagas[$key] = ['raga_name_en' => trim($en), 'raga_name_ta' => $this->nullIfEmpty($ta), 'source' => 'Rasi Details'];
                }
                $preview['new_recommended_ragas'][] = ['raga_name_en' => trim($en), 'raga_name_ta' => $this->nullIfEmpty($ta), 'existing' => false];
            }
        }
        return $preview;
    }

    private function resolveOrCollectDirector($nameEn, $nameTa, $existingDirectors, array &$newDirectors, array &$issues, string $sheet, int $row): array
    {
        $en = trim((string) $nameEn); $ta = trim((string) $nameTa);
        if ($en === '' && $ta === '') return ['id' => null];
        if ($en === '' && $ta !== '') {
            $issues[] = 'Director English name is required when adding a new director reference.';
            return ['id' => null];
        }
        $match = $this->findDirector($en, $ta, $existingDirectors);
        if ($match) return ['id' => (int) $match->id, 'name_en' => $match->director_name_en];
        $key = $this->normName($en);
        if ($key !== '' && !isset($newDirectors[$key])) {
            $newDirectors[$key] = ['director_name_en' => $en, 'director_name_ta' => $this->nullIfEmpty($ta), 'source' => $sheet];
        }
        return ['id' => null, 'new' => true, 'name_en' => $en];
    }

    private function parseRagaPairs($enRaw, $taRaw, string $type, $existingRagas, array &$newRagas, array &$issues, string $sheet, int $row, bool $required): array
    {
        $enList = $this->splitSemicolon((string) $enRaw);
        $taList = $this->splitSemicolon((string) $taRaw);
        if ($required && empty($enList) && empty($taList)) $issues[] = 'Raga is required for Carnatic rows.';
        $out = [];
        foreach ($enList as $i => $en) {
            $ta = $taList[$i] ?? null;
            if (trim((string)$en) === '' && trim((string)$ta) === '') continue;
            $match = $this->findRaga($en, $ta, $existingRagas);
            if (!$match) {
                if (trim((string)$en) === '') { $issues[] = 'Raga English name is required when adding a new raga.'; continue; }
                $key = $this->normName($en);
                if ($key !== '' && !isset($newRagas[$key])) $newRagas[$key] = ['raga_name_en' => trim($en), 'raga_name_ta' => $this->nullIfEmpty($ta), 'source' => $sheet];
            }
            $out[] = ['raga_name_en' => $this->nullIfEmpty($en), 'raga_name_ta' => $this->nullIfEmpty($ta), 'association_type' => $type, 'display_order' => count($out), 'status' => 'PUBLISH'];
        }
        return $out;
    }

    private function findDirector($en, $ta, $existingDirectors)
    {
        $enN = $this->normName($en); $taN = $this->normName($ta);
        foreach ($existingDirectors as $d) {
            if ($enN !== '' && $this->normName($d->director_name_en) === $enN) return $d;
            if ($taN !== '' && $this->normName($d->director_name_ta) === $taN) return $d;
        }
        return null;
    }
    private function findRaga($en, $ta, $existingRagas)
    {
        $enN = $this->normName($en); $taN = $this->normName($ta);
        foreach ($existingRagas as $r) {
            if ($enN !== '' && $this->normName($r->raga_name_en) === $enN) return $r;
            if ($taN !== '' && $this->normName($r->raga_name_ta) === $taN) return $r;
        }
        return null;
    }
    private function resolveDirectorId($en, $ta, array $map): ?int
    {
        foreach ([$en,$ta] as $name) { $k = $this->normName($name); if ($k !== '' && isset($map[$k])) return (int) $map[$k]; }
        return null;
    }
    private function resolveRagaId($en, $ta, array $map): ?int
    {
        foreach ([$en,$ta] as $name) { $k = $this->normName($name); if ($k !== '' && isset($map[$k])) return (int) $map[$k]; }
        return null;
    }

    private function validateYoutube($url, array &$issues): array
    {
        $url = trim((string) $url);
        if ($url === '') return ['url' => null, 'id' => null];
        $id = $this->musicService->normalizeYoutubeVideoId(null, $url);
        $normalized = $this->musicService->normalizeYoutubeUrl($url, $id);
        $parts = @parse_url($url);
        $host = strtolower(preg_replace('/^www\./', '', (string) ($parts['host'] ?? '')));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $validHost = in_array($host, ['youtube.com','m.youtube.com','music.youtube.com','youtu.be'], true);
        $validScheme = in_array($scheme, ['http','https'], true);
        if (!$validHost || !$validScheme || !$id || !preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
            $issues[] = 'Invalid YouTube URL: ' . mb_substr($url, 0, 120);
            return ['url' => null, 'id' => null];
        }
        return ['url' => $normalized, 'id' => $id];
    }

    private function parseBool($value, string $field, array &$issues, bool $default=false): bool
    {
        $v = strtolower(trim((string) $value));
        if ($v === '') return $default;
        if (in_array($v, ['yes','y','true','1'], true)) return true;
        if (in_array($v, ['no','n','false','0'], true)) return false;
        $issues[] = $field . ' must be Yes or No.';
        return $default;
    }

    private function readHeader($sheet, int $count): array
    {
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $col = Coordinate::stringFromColumnIndex($i);
            $out[] = trim((string) $sheet->getCell($col . '1')->getValue());
        }
        return $out;
    }
    private function readRow($sheet, int $row, int $count): array
    {
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $col = Coordinate::stringFromColumnIndex($i);
            $value = $sheet->getCell($col . $row)->getCalculatedValue();
            $out[] = is_string($value) ? trim($value) : ($value === null ? '' : trim((string) $value));
        }
        return $out;
    }
    private function headersMatch(array $actual, array $expected): bool
    {
        if (count($actual) !== count($expected)) return false;
        foreach ($expected as $i => $name) {
            if ($this->normName($actual[$i] ?? '') !== $this->normName($name)) return false;
        }
        return true;
    }
    private function isEmptyRow(array $values): bool
    {
        foreach ($values as $v) { if (trim((string)$v) !== '') return false; }
        return true;
    }
    private function splitSemicolon(string $value): array
    {
        $value = trim($value);
        if ($value === '') return [];
        $parts = preg_split('/[;|]/', $value);
        return array_values(array_filter(array_map(fn ($p) => trim((string)$p), $parts), fn ($p) => $p !== ''));
    }
    private function normName($value): string
    {
        $v = mb_strtolower(trim((string) ($value ?? '')));
        $v = preg_replace('/s+/u', ' ', $v);
        return trim((string) $v);
    }
    private function nullIfEmpty($value): ?string
    {
        $v = trim((string) ($value ?? ''));
        return $v === '' ? null : $v;
    }
    private function decodeJson($value): array
    {
        if (is_array($value)) return $value;
        if (!is_string($value) || trim($value) === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
    private function rowError(string $worksheet, $rowNumber, string $message): array
    {
        return ['worksheet'=>$worksheet,'row_number'=>$rowNumber,'song_name_en'=>'','song_name_ta'=>'','category_key'=>strtolower($worksheet),'action'=>'Reject','status'=>'Error','message'=>$message,'youtube_video_id'=>null];
    }
    private function historyPayload($h, bool $includeErrors = false): array
    {
        $payload = [
            'id' => (int) $h->id,
            'rasi_id' => (int) $h->rasi_id,
            'rasi' => $h->rasi ? ['id'=>(int)$h->rasi->id,'code'=>$h->rasi->rasi_code,'name_en'=>$h->rasi->rasi_name_en,'name_ta'=>$h->rasi->rasi_name_ta] : null,
            'file_name' => $h->file_name,
            'import_mode' => $h->import_mode,
            'cinema_records' => (int) ($h->cinema_records ?? 0),
            'carnatic_records' => (int) ($h->carnatic_records ?? 0),
            'lyricist_records' => (int) ($h->lyricist_records ?? 0),
            'total_records' => (int) ($h->total_records ?? 0),
            'inserted_records' => (int) ($h->inserted_records ?? 0),
            'updated_records' => (int) ($h->updated_records ?? 0),
            'duplicate_records' => (int) ($h->duplicate_records ?? 0),
            'rejected_records' => (int) ($h->rejected_records ?? 0),
            'import_status' => $h->import_status,
            'uploaded_by' => $h->uploaded_by,
            'remarks' => $h->remarks,
            'created_at' => optional($h->created_at)->toIso8601String(),
        ];
        if ($includeErrors) $payload['error_details'] = $this->decodeJson($h->error_details);
        return $payload;
    }

    private function writeHeaderRow($sheet, array $headers): void
    {
        foreach ($headers as $i => $header) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col . '1', $header);
        }
    }
    private function styleSheet($sheet, int $cols, int $width): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($cols);
        $sheet->freezePane('A2');
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A1:{$lastCol}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('6B3A1E');
        $sheet->getStyle("A1:{$lastCol}1")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(22);
        for ($i = 1; $i <= $cols; $i++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setWidth($width);
        }
    }
}
