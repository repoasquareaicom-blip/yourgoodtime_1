<?php

namespace App\Http\Controllers;

use App\Models\PredictionRequest;
use App\Models\User;
use App\Services\AstrologyApiService;
use App\Services\PublicRagaVideos;
use App\Services\RagaApiAuditService;
use App\Services\RagaHoroscopeService;
use App\Services\RagaLabHistoryService;
use App\Services\RagaRecommendationAuditService;
use App\Services\RagaRecommendationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class PersonalizedMusicController extends Controller
{
    private const SOURCE = RagaRecommendationAuditService::SOURCE_PUBLIC_MUSIC;

    private const LABELS = [
        'Q1' => 'Marriage Delay', 'Q2' => 'Marriage and Family Harmony',
        'Q3' => 'Stress and Peace of Mind', 'Q4' => 'Children and Family',
        'Q5' => 'Health and Well-being', 'Q6' => 'Money and Savings',
        'Q7' => 'Debt Concerns', 'Q8' => 'Job and Career',
        'Q9' => 'Business and Growth', 'Q10' => 'Property, Home and Vehicle',
    ];

    public function __construct(
        private RagaHoroscopeService $charts,
        private RagaLabHistoryService $history,
        private RagaRecommendationAuditService $audit,
        private RagaApiAuditService $calls,
        private AstrologyApiService $api,
        private PublicRagaVideos $videos,
    ) {}

    public function questions(Request $request, RagaRecommendationService $rules): JsonResponse
    {
        $user = $request->user('sanctum');
        $birth = null;
        if ($user instanceof User && filled($user->email)) {
            $profile = PredictionRequest::query()->completedBirthProfile($user->email)
                ->first(['date_of_birth', 'time_of_birth', 'place_of_birth', 'country',
                    'country_code', 'latitude', 'longitude', 'timezone']);
            if ($profile) {
                $birth = $profile->getAttributes();
                $birth['date_of_birth'] = $profile->date_of_birth->format('Y-m-d');
                $birth['time_of_birth'] = substr($profile->time_of_birth, 0, 5);
            }
        }

        $questions = [];
        foreach ($rules->questions() as $row) {
            $code = $row['question_code'];
            if (isset(self::LABELS[$code])) {
                $questions[] = ['code' => $code, 'label' => self::LABELS[$code]];
            }
        }

        return $this->reply([
            'questions' => $questions, 'profile' => $birth, 'registered' => $user instanceof User,
            'guest_session' => $user ? null : ($this->guestSession($request) ?? Crypt::encryptString('music:'.bin2hex(random_bytes(32)))),
        ]);
    }

    // Separate session credential for the cross-origin SPA. Never put it in URLs.
    private function guestSession(Request $request): ?string
    {
        $session = $request->header('X-Music-Session');
        if (! $session || strlen($session) > 1024) {
            return null;
        }
        try {
            return preg_match('/^music:[a-f0-9]{64}$/D', Crypt::decryptString($session)) ? $session : null;
        } catch (DecryptException) {
            return null;
        }
    }

    public function horoscope(Request $request): JsonResponse
    {
        return $this->run($request, false);
    }

    public function question(Request $request): JsonResponse
    {
        return $this->run($request, true);
    }

    private function run(Request $request, bool $question): JsonResponse
    {
        $started = microtime(true);
        $actor = $this->audit->resolveActor($request, self::SOURCE);
        $id = $this->audit->newRequestId();
        $log = $actor + [
            'request_id' => $id, 'input_mode' => 'BIRTH_DETAILS',
            'action_type' => $question ? 'QUESTION' : 'DASHA_BHUKTI',
        ];
        $status = 500;
        $lock = null;
        $attempted = false;
        $calculating = false;
        $this->api->setRagaAuditContext(['request_id' => $id, 'access_source' => self::SOURCE]);
        try {
            abort_unless($request->isJson() && ! $request->query->count(), 422, 'Please submit details in the form.');
            $identity = $actor['actor_id'] !== null ? $actor['actor_type'].':'.$actor['actor_id'] : $this->guestSession($request);
            abort_unless($identity, 410, 'Your session expired. Refresh the music page and try again.');
            $key = 'public-music:'.hash('sha256', $identity);
            $lock = Cache::lock($key.':busy', 330);
            abort_unless($lock->get(), 409, 'A calculation is already in progress. Please wait and try again.');
            $saved = Cache::get($key);
            $context = $saved ? Crypt::decrypt($saved) : null;
            if (($context['expires'] ?? 0) <= now()->timestamp) {
                $context = null;
            }
            $output = [];
            if ($question) {
                $result = $this->concern($request, $context, $log);
            } else {
                $birth = $this->birth($request);
                $fingerprint = hash('sha256', json_encode($this->charts->buildBirthPayload($birth), JSON_THROW_ON_ERROR));
                if (! $context || $context['fingerprint'] !== $fingerprint) {
                    $this->reserveBudget($request, $key);
                    Cache::forget($key);
                    $attempted = true;
                    $calculating = true;
                    $chart = $this->charts->calculate($birth, false);
                    $calculating = false;
                    $context = $this->saveContext($key, $fingerprint, $birth, $chart);
                }
                $chart = $context['chart'];
                $log['lagna_code'] = $chart['lagna']['code'];
                $log['horoscope_history_id'] = $context['history'];
                $result = $chart['dasha_bhukti_recommendation'];
                $output = $this->summary($context);
            }

            $log['input'] = $result['input'] ?? null;
            $log['matched_rule_id'] = $this->audit->matchedRuleId($result);
            $log['result'] = $this->audit->resultSnapshot($result);
            $output['recommendations'] = $this->videos->collections($result['recommendations'] ?? []);
            if ($result['found'] ?? false) {
                $log['result'] = app(\App\Services\RagaValidation::class)->capture(
                    $log['result'], $output['recommendations'], $attempted ? 'NEW' : 'CACHE'
                );
            }
            $log['status'] = $result ? $this->audit->statusForResult($result) : 'UNAVAILABLE';
            $status = 200;

            return $this->reply($output);
        } catch (ValidationException $e) {
            $status = $calculating ? 502 : 422;
            $log['status'] = $calculating ? 'PROVIDER_ERROR' : 'VALIDATION_ERROR';

            return $this->reply(['message' => $calculating ? 'Unable to validate your chart. Please try again later.'
                : ($question ? 'Please check your selection and calculate your chart again.' : 'Check your birth date, time and selected birthplace.')], $status);
        } catch (HttpException $e) {
            $status = $e->getStatusCode();
            $log['status'] = $status === 502 ? 'PROVIDER_ERROR' : 'VALIDATION_ERROR';

            return $this->reply(['message' => $e->getMessage()], $status);
        } catch (Throwable $e) {
            $status = $calculating ? 502 : 503;
            $log['status'] = $calculating ? 'PROVIDER_ERROR' : 'SYSTEM_ERROR';
            $log['error_code'] = class_basename($e);

            return $this->reply(['message' => 'Unable to load your Raagas right now. Please try again.'], $status);
        } finally {
            $this->api->setRagaAuditContext(null);
            $lock?->release();
            if ($status >= 400) {
                $log['error_code'] ??= 'HTTP_'.$status;
            }
            $log['http_status'] = $status;
            $log['api_call_count'] = $attempted ? rescue(fn () => DB::table('music_raga_api_history')->where('request_id', $id)->count(), 0, false) : 0;
            $log['response_time_ms'] = round((microtime(true) - $started) * 1000);
            $recommendation = $this->audit->log($log);
            if ($attempted) {
                $this->calls->linkRequest($id, $recommendation, $log['horoscope_history_id'] ?? null);
            }
        }
    }

    private function concern(Request $request, ?array $context, array &$log): array
    {
        $input = $request->validate([
            'context' => 'required|string|size:64',
            'question_code' => 'required|string|in:'.implode(',', array_keys(self::LABELS)),
        ]);
        abort_unless($context && hash_equals($context['token'], $input['context']), 410,
            'This chart has expired. Select Find My Raagas again.');
        $log['question_code'] = $input['question_code'];
        $log['horoscope_history_id'] = $context['history'];
        $log['lagna_code'] = $context['chart']['lagna']['code'];

        return $this->charts->questionRecommendation([
            'lagna_code' => $log['lagna_code'],
            'planet_houses' => $context['chart']['planet_houses'],
        ], $input['question_code']);
    }

    private function saveContext(string $key, string $fingerprint, array $birth, array $chart): array
    {
        $expires = now()->addMinutes(config('music.context_minutes'))->timestamp;
        foreach (['current_dasha', 'current_bhukti'] as $period) {
            $range = $chart[$period];
            abort_if($range['date_issues'] || $range['start'] > now($chart['calculation_timezone'])->format('Y-m-d H:i'),
                502, 'Current period dates are unavailable. Please try again later.');
            $expires = min($expires, CarbonImmutable::parse($range['end'], $chart['calculation_timezone'])->timestamp);
        }
        abort_if($expires <= now()->timestamp, 502, 'The current period has ended. Please try again later.');
        $history = $this->history->storeCalculation($birth, $chart, null, self::SOURCE);
        $context = [
            'token' => bin2hex(random_bytes(32)), 'history' => $history->id,
            'fingerprint' => $fingerprint, 'chart' => $chart, 'expires' => $expires,
        ];
        Cache::put($key, Crypt::encrypt($context), $expires - now()->timestamp);

        return $context;
    }

    private function summary(array $context): array
    {
        $chart = $context['chart'];
        $output = Arr::only($chart, ['lagna', 'current_dasha', 'current_bhukti']);
        $output['planetary_positions'] = array_map(fn ($p) => Arr::only($p,
            ['planet', 'label', 'sign', 'sign_number', 'house']), $chart['planetary_positions']);
        $output['context'] = $context['token'];

        return $output;
    }

    private function birth(Request $request): array
    {
        $birth = $request->validate([
            'date_of_birth' => 'required|date_format:Y-m-d|after:0001-01-01',
            'time_of_birth' => 'required|date_format:H:i',
            'timezone' => 'required|string|max:64|timezone:all_with_bc',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'place_of_birth' => 'required|string|max:255',
            'country' => 'nullable|string|max:120', 'country_code' => 'nullable|string|max:10',
        ]);
        $local = $birth['date_of_birth'].' '.$birth['time_of_birth'];
        $date = CarbonImmutable::parse($local, $birth['timezone']);
        if ($date->isFuture() || $date->format('Y-m-d H:i') !== $local) {
            throw ValidationException::withMessages(['date_of_birth' => 'Invalid date or time.']);
        }

        return $birth;
    }

    private function reserveBudget(Request $request, string $key): void
    {
        // Serialize reservations only. A failed bundle still consumes its reservation.
        $reserved = Cache::lock('music:budget-lock', 10)->get(function () use ($key, $request) {
            $daily = 'music:provider:'.now('UTC')->toDateString();
            $limits = [$key.':hour', 'music:hour:'.hash('sha256', $request->ip())];
            foreach ($limits as $limit) {
                if (RateLimiter::tooManyAttempts($limit, config('music.calculations_per_hour'))) {
                    return false;
                }
            }
            $cost = RagaHoroscopeService::BASE_API_CALL_COUNT;
            if (RateLimiter::attempts($daily) + $cost > config('music.provider_calls_per_day')) {
                return false;
            }
            RateLimiter::increment($daily, 86400, $cost);
            foreach ($limits as $limit) {
                RateLimiter::hit($limit, 3600);
            }

            return true;
        });
        abort_unless($reserved, 429, 'Calculation limit reached. Please try again later.');
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
