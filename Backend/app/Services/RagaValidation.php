<?php

namespace App\Services;

use App\Models\MusicRagaCalculationHistory;
use App\Models\MusicRagaRecommendationHistory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class RagaValidation
{
    public function __construct(private PublicRagaVideos $videos) {}

    // Match RaagaCollection's global cards and independent category memberships.
    public function listing(array $collections): array
    {
        $numbers = array_column($collections, 'raga_number');
        $categories = ['PIANO' => [], 'CLASSICAL' => [], 'MOVIE' => []];
        $ids = $groups = $references = [];
        foreach ($collections as $raga) {
            $number = $raga['raga_number'];
            $groups[$number] ??= array_fill_keys(array_keys($categories), []);
            foreach ($raga['videos'] as $video) {
                $category = $video->category;
                if (!isset($categories[$category])) {
                    continue;
                }
                $id = $video->youtube_video_id;
                $ids[$id] = $categories[$category][$id] = $groups[$number][$category][$id] = $id;
                if (!empty($video->source_references)) {
                    $references[] = [$number, $category, $id, $video->source_references];
                }
            }
        }
        return [
            'raga_numbers' => $numbers, 'raga_count' => count($groups),
            'video_ids' => array_values($ids), 'video_count' => count($ids),
            'categories' => array_map('count', $categories),
            'by_raga' => array_map(fn ($group) => array_map('count', $group), $groups),
            'references' => array_values(array_unique($references, SORT_REGULAR)),
        ];
    }

    // Use the full natural key independently of the recommendation engine and returned rule ID.
    private function expected(array $input): array
    {
        $question = isset($input['question_code']);
        $keys = $question ? ['lagna_code', 'question_code', 'lord_planet', 'lord_house']
            : ['lagna_code', 'dasha_lord', 'dasha_house', 'bhukti_lord', 'bhukti_house'];
        $where = Arr::only($input, $keys);
        if (count(array_filter($where)) !== count($keys)) {
            return ['error' => 'Incomplete lookup inputs'];
        }
        $rules = DB::table($question ? 'music_question_raga_rules' : 'music_dasha_bhukti_rules')
            ->where($where)->limit(2)->get();
        if ($rules->count() !== 1) {
            return ['error' => $rules->isEmpty() ? 'No exact rule' : 'Multiple exact rules'];
        }
        $rule = $rules->first();
        $numbers = [(int) $rule->raga_1_number, (int) $rule->raga_2_number, (int) $rule->raga_3_number];
        $collections = $this->videos->collections(array_map(fn ($n) => ['raga_number' => $n], $numbers), true);

        return [
            'rule_id' => (int) $rule->id,
            'source' => $question ? 'Excel row '.$rule->source_excel_row : 'Serial #'.$rule->source_serial,
        ] + $this->listing($collections);
    }

    public function capture(array $snapshot, array $collections, string $origin): array
    {
        $snapshot['retrieval'] = ['origin' => $origin] + $this->listing($collections);
        // Freeze the independent reference now. Later edits must never rewrite this baseline.
        $snapshot['expected'] = rescue(fn () => $this->expected($snapshot['input']));
        return $snapshot;
    }

    public function validate(int $id): array
    {
        $row = MusicRagaRecommendationHistory::findOrFail($id);
        $raw = json_decode($row->result_json ?? '', true);
        $snapshot = $raw['dasha_bhukti_recommendation'] ?? $raw;
        abort_unless(($snapshot['found'] ?? false) && !empty($snapshot['input']), 422, 'No saved recommendation inputs.');
        $input = $snapshot['input'];
        $lookup = $input;
        $chart = $row->horoscope_history_id ? MusicRagaCalculationHistory::find($row->horoscope_history_id) : null;
        if ($chart) {
            $lookup['lagna_code'] = $chart->lagna_code;
            if (isset($input['question_code'])) {
                $lookup['lord_house'] = $chart->planet_houses_json[$input['lord_planet'] ?? ''] ?? null;
            } else {
                foreach (['dasha', 'bhukti'] as $period) {
                    // Explicit timeline selections may differ from the period at calculation.
                    if ($row->access_source === 'PUBLIC_MUSIC' || $row->action_type !== 'DASHA_BHUKTI') {
                        $lookup[$period.'_lord'] = $chart->{$period.'_at_calculation_json'}['lord'] ?? null;
                    }
                    $lookup[$period.'_house'] = $chart->planet_houses_json[$lookup[$period.'_lord'] ?? ''] ?? null;
                }
            }
        }
        $actual = [
            'rule_id' => $row->matched_rule_id ?? $snapshot['matched_rule']['id'] ?? null,
            'source' => $snapshot['matched_rule']['source_excel_reference'] ?? null,
            'raga_numbers' => array_column($snapshot['recommendations'] ?? [], 'raga_number'),
            'video_ids' => $snapshot['retrieval']['video_ids'] ?? null,
        ];
        $original = $snapshot['expected'] ?? null;
        $current = $this->expected($lookup);
        return [
            'input' => $input, 'lookup' => $lookup, 'actual' => $actual,
            'chart_matches' => $chart ? $lookup == $input : null,
            'original' => $this->compare($original, $actual),
            'current' => $this->compare($current, $actual),
            'master_changed' => $original && $lookup == $input ? $original != $current : null,
        ];
    }

    private function compare(?array $expected, array $actual): ?array
    {
        if (!$expected || isset($expected['error'])) {
            return $expected;
        }
        $ids = $actual['video_ids'];
        $missing = $ids === null ? null : array_values(array_diff($expected['video_ids'], $ids));
        $unexpected = $ids === null ? null : array_values(array_diff($ids, $expected['video_ids']));
        $ruleMatches = $actual['rule_id'] === $expected['rule_id']
            && $actual['raga_numbers'] === $expected['raga_numbers']
            && $actual['source'] === $expected['source'];
        return $expected + [
            'rule_matches' => $ruleMatches, 'missing' => $missing, 'unexpected' => $unexpected,
            'matches' => $ids === null ? null : $ruleMatches && !$missing && !$unexpected,
        ];
    }
}
