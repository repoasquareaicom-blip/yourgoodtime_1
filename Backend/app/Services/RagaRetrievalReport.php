<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RagaRetrievalReport
{
    private const TABLE = 'music_raga_recommendation_history';

    private function rows(): Builder
    {
        // Project only small fields, never the saved mapping references or birth inputs.
        return DB::table(self::TABLE)
            ->whereIn('action_type', ['DASHA_BHUKTI', 'QUESTION', 'HOROSCOPE_CALCULATION', 'RECALCULATE'])
            ->whereIn('status', ['SUCCESS', 'PARTIAL'])
            ->whereNotNull('horoscope_history_id')
            ->whereNull('input_json->retest_of_recommendation_history_id')
            ->select(['horoscope_history_id', 'access_source', 'action_type', 'created_at',
                'result_json->found as found', 'result_json->retrieval->origin as origin',
                'result_json->dasha_bhukti_recommendation->found as chart_found',
                'result_json->dasha_bhukti_recommendation->retrieval->origin as chart_origin']);
    }

    public function publicTotals(CarbonImmutable $from, CarbonImmutable $end): ?array
    {
        return $this->summarize($from, $end, false);
    }

    public function publicAnalytics(?CarbonImmutable $from, CarbonImmutable $end): ?array
    {
        return $this->summarize($from, $end, true);
    }

    private function summarize(?CarbonImmutable $from, CarbonImmutable $end, bool $details): ?array
    {
        if (!Schema::hasTable(self::TABLE)) {
            return null;
        }
        $rows = $this->rows()->where('access_source', 'PUBLIC_MUSIC')->where('actor_type', '!=', 'ADMIN')
            ->where('status', 'SUCCESS')->whereIn('action_type', ['DASHA_BHUKTI', 'QUESTION'])
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from->setTimezone(config('app.timezone'))))
            ->where('created_at', '<', $end->setTimezone(config('app.timezone')))
            ->addSelect(['result_json->recommendations as ragas', 'result_json->retrieval->video_count as videos']);
        $totals = ['retrievals' => 0, 'ragas' => 0, 'videos' => 0, 'unique_horoscopes' => 0,
            'current_period' => 0, 'life_concern' => 0, 'unknown_videos' => 0];
        // Group the stream by chart to count distinct charts without retaining every ID.
        $rows->orderBy('horoscope_history_id');
        if ($details) {
            $rows->addSelect(['question_code', 'result_json->input->question_code as saved_question']);
        }
        $previous = null;
        $frequencies = $chartCounts = $seen = $questions = $daily = [];
        foreach ($rows->cursor() as $row) {
            if (!filter_var($row->found, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            if ($previous !== $row->horoscope_history_id) {
                $totals['unique_horoscopes']++;
                $previous = $row->horoscope_history_id;
                $seen = [];
            }
            $totals['retrievals']++;
            $totals[$row->action_type === 'QUESTION' ? 'life_concern' : 'current_period']++;
            $numbers = array_unique(array_column(json_decode($row->ragas ?? '[]', true) ?: [], 'raga_number'));
            $totals['ragas'] += count($numbers);
            if (is_numeric($row->videos)) {
                $totals['videos'] += (int) $row->videos;
            } else {
                $totals['unknown_videos']++;
            }
            if (!$details) {
                continue;
            }

            foreach ($numbers as $number) {
                if (!is_numeric($number) || $number < 1 || $number > 72 || (int) $number != $number) {
                    continue;
                }
                $number = (int) $number;
                $frequencies[$number] = ($frequencies[$number] ?? 0) + 1;
                if (!isset($seen[$number])) {
                    $chartCounts[$number] = ($chartCounts[$number] ?? 0) + 1;
                    $seen[$number] = true;
                }
            }
            $date = CarbonImmutable::parse($row->created_at, config('app.timezone'))
                ->setTimezone('Asia/Kolkata')->toDateString();
            $daily[$date] ??= ['retrievals' => 0, 'new' => 0, 'cache' => 0, 'concerns' => 0, 'unknown' => 0];
            $daily[$date]['retrievals']++;
            if ($row->action_type === 'QUESTION') {
                $code = $row->question_code ?: ($row->saved_question ?: 'Unknown');
                $questions[$code] = ($questions[$code] ?? 0) + 1;
                $daily[$date]['concerns']++;
            } else {
                $bucket = match ($row->origin) {
                    'NEW' => 'new', 'CACHE' => 'cache', default => 'unknown',
                };
                $daily[$date][$bucket]++;
            }
        }
        if (!$details) {
            return $totals;
        }

        // Masters supply display labels only. Never re-run a historical rule.
        $names = DB::table('music_melakarta_raga_details')->whereIn('raga_number', array_keys($frequencies))
            ->pluck('raga_name_en', 'raga_number');
        $labels = DB::table('music_question_master')->whereIn('question_code', array_keys($questions))
            ->pluck('question_ta', 'question_code');
        ksort($frequencies, SORT_NUMERIC);
        arsort($frequencies, SORT_NUMERIC);
        ksort($questions, SORT_NATURAL);
        arsort($questions, SORT_NUMERIC);
        ksort($daily);
        $ranking = $concerns = [];
        foreach ($frequencies as $number => $times) {
            $ranking[] = [
                'number' => $number, 'name' => $names->get($number), 'times' => $times,
                'horoscopes' => $chartCounts[$number],
            ];
        }
        foreach ($questions as $code => $times) {
            $concerns[] = ['code' => $code, 'label' => $labels->get($code), 'times' => $times];
        }

        return $totals + [
            'unique_ragas' => count($ranking), 'ranking' => $ranking, 'concerns' => $concerns,
            'daily' => $daily, 'unknown_origins' => array_sum(array_column($daily, 'unknown')),
        ];
    }

    public function byHoroscope(array $ids): array
    {
        $stats = array_fill_keys($ids, ['total' => 0, 'last_ist' => null, 'public' => 0, 'admin' => 0,
            'new' => 0, 'cache' => 0, 'unknown' => 0]);
        $rows = $this->rows()->whereIn('horoscope_history_id', $ids)
            ->whereIn('access_source', ['PUBLIC_MUSIC', 'ADMIN_LAB'])->orderBy('created_at');
        foreach ($rows->cursor() as $row) {
            if (!filter_var($row->found ?? $row->chart_found, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            $item = &$stats[$row->horoscope_history_id];
            $item['total']++;
            $item[$row->access_source === 'PUBLIC_MUSIC' ? 'public' : 'admin']++;
            $origin = $row->origin ?? $row->chart_origin ?? match ($row->action_type) {
                'QUESTION' => 'CACHE',
                'HOROSCOPE_CALCULATION', 'RECALCULATE' => 'NEW',
                default => 'UNKNOWN',
            };
            $item[strtolower($origin)]++;
            $item['last_ist'] = CarbonImmutable::parse($row->created_at, config('app.timezone'))
                ->setTimezone('Asia/Kolkata')->toDateTimeString();
            unset($item);
        }
        return $stats;
    }
}
