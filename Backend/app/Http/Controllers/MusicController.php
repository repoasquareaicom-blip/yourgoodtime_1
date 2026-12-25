<?php

namespace App\Http\Controllers;

use App\Models\MusicDirector;
use App\Services\MusicService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MusicController extends Controller
{
    public function __construct(private readonly MusicService $musicService)
    {
    }

    public function config(): JsonResponse
    {
        $settings = $this->musicService->settings();

        return response()->json([
            'success' => true,
            'data' => $settings,
        ]);
    }

    public function rasis(): JsonResponse
    {
        $rasis = $this->musicService->listPublishedRasis()
            ->map(fn ($rasi) => $this->musicService->rasiPayload($rasi));

        return response()->json([
            'success' => true,
            'data' => $rasis->values(),
        ]);
    }

    public function showRasi(string $rasiCode): JsonResponse
    {
        $rasiCode = $this->normalizeRasiCode($rasiCode);
        if ($rasiCode === null) {
            return response()->json(['success' => false, 'message' => 'Invalid Rasi code.'], 422);
        }

        $rasi = $this->musicService->findPublishedRasiByCode($rasiCode);
        if (!$rasi) {
            return response()->json(['success' => false, 'message' => 'Rasi not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->musicService->rasiPayload($rasi),
        ]);
    }

    public function songs(Request $request, string $rasiCode): JsonResponse
    {
        $rasiCode = $this->normalizeRasiCode($rasiCode);
        if ($rasiCode === null) {
            return response()->json(['success' => false, 'message' => 'Invalid Rasi code.'], 422);
        }

        $rasi = $this->musicService->findPublishedRasiByCode($rasiCode);
        if (!$rasi) {
            return response()->json(['success' => false, 'message' => 'Rasi not found.'], 404);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'director_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $search = isset($validated['search']) ? trim((string) $validated['search']) : null;
        $directorId = isset($validated['director_id']) ? (int) $validated['director_id'] : null;

        $songs = $this->musicService->listSongsForRasi((int) $rasi->id, $search, $directorId)
            ->map(fn ($row) => $this->musicService->songPayload($row))
            ->values();

        $directors = $this->musicService->listDirectorsForRasi((int) $rasi->id)
            ->map(fn ($d) => [
                'id' => (int) $d->id,
                'name_en' => (string) $d->director_name_en,
                'name_ta' => $d->director_name_ta,
            ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'rasi' => [
                    'id' => (int) $rasi->id,
                    'code' => (string) $rasi->rasi_code,
                ],
                'filters' => [
                    'search' => $search ?? '',
                    'director_id' => $directorId,
                ],
                'directors' => $directors,
                'songs' => $songs,
            ],
        ]);
    }

    public function directors(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rasi' => ['nullable', 'string', 'max:30'],
        ]);

        $rasiCode = isset($validated['rasi']) ? $this->normalizeRasiCode((string) $validated['rasi']) : null;
        if (isset($validated['rasi']) && trim((string) $validated['rasi']) !== '' && $rasiCode === null) {
            return response()->json(['success' => false, 'message' => 'Invalid Rasi code.'], 422);
        }

        if ($rasiCode !== null) {
            $rasi = $this->musicService->findPublishedRasiByCode($rasiCode);
            if (!$rasi) {
                return response()->json(['success' => false, 'message' => 'Rasi not found.'], 404);
            }
            $directors = $this->musicService->listDirectorsForRasi((int) $rasi->id);
        } else {
            $directors = MusicDirector::query()
                ->where('status', MusicService::STATUS_PUBLISH)
                ->orderBy('display_order')
                ->orderBy('director_name_en')
                ->get(['id', 'director_name_en', 'director_name_ta']);
        }

        return response()->json([
            'success' => true,
            'data' => $directors->map(fn ($d) => [
                'id' => (int) $d->id,
                'name_en' => (string) $d->director_name_en,
                'name_ta' => $d->director_name_ta,
            ])->values(),
        ]);
    }

    public function bannerMessages(): JsonResponse
    {
        $settings = $this->musicService->settings();
        $messages = $this->musicService->listBannerMessages()
            ->map(fn ($m) => [
                'id' => (int) $m->id,
                'message_en' => $m->message_en,
                'message_ta' => $m->message_ta,
                'display_order' => (int) $m->display_order,
            ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'rotation_enabled' => (bool) ($settings['rotating_messages_enabled'] ?? true),
                'interval_seconds' => (int) ($settings['message_rotation_interval'] ?? 6),
                'messages' => $messages,
            ],
        ]);
    }

    private function normalizeRasiCode(string $value): ?string
    {
        $value = strtolower(trim($value));
        if ($value === '' || !preg_match('/^[a-z]{3,30}$/', $value)) {
            return null;
        }

        return $value;
    }
}

