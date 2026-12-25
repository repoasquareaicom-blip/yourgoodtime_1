<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RagaRecommendationService
{
    public const PLANETS = ['sun', 'moon', 'mars', 'mercury', 'jupiter', 'venus', 'saturn', 'rahu', 'ketu'];

    public function config(): array
    {
        $counts = [
            'melakarta_ragas' => DB::table('music_melakarta_ragas')->count(),
            'questions' => DB::table('music_question_master')->count(),
            'dasha_bhukti_rules' => DB::table('music_dasha_bhukti_rules')->count(),
            'question_rules' => DB::table('music_question_raga_rules')->count(),
        ];

        $lagnas = DB::table('music_rasis')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get(['rasi_code', 'rasi_name_en', 'rasi_name_ta', 'zodiac_symbol'])
            ->map(fn ($r) => [
                'code' => (string) $r->rasi_code,
                'name_en' => (string) $r->rasi_name_en,
                'name_ta' => $r->rasi_name_ta,
                'zodiac_symbol' => $r->zodiac_symbol,
            ])->values()->all();

        $dashaLagnas = DB::table('music_dasha_bhukti_rules')
            ->select('lagna_code')
            ->distinct()
            ->pluck('lagna_code')
            ->map(fn ($v) => strtolower(trim((string) $v)))
            ->values()
            ->all();

        $questionLagnas = DB::table('music_question_raga_rules')
            ->select('lagna_code')
            ->distinct()
            ->pluck('lagna_code')
            ->map(fn ($v) => strtolower(trim((string) $v)))
            ->values()
            ->all();

        $planets = array_map(fn ($p) => ['code' => $p, 'label' => ucfirst($p)], self::PLANETS);

        return [
            'counts' => $counts,
            'lagnas' => $lagnas,
            'planets' => $planets,
            'houses' => range(1, 12),
            'availability' => [
                'dasha_bhukti_lagnas' => $dashaLagnas,
                'question_lagnas' => $questionLagnas,
            ],
        ];
    }

    public function questions(): array
    {
        return DB::table('music_question_master')
            ->orderBy('display_order')
            ->get(['question_code', 'display_order', 'category', 'question_ta', 'related_house'])
            ->map(fn ($q) => [
                'question_code' => (string) $q->question_code,
                'display_order' => (int) $q->display_order,
                'category' => (string) $q->category,
                'question_ta' => (string) $q->question_ta,
                'related_house' => (int) $q->related_house,
            ])->values()->all();
    }

    public function questionContext(string $lagnaCode, string $questionCode): array
    {
        $lagnaCode = $this->normalizeLagnaCode($lagnaCode);
        $questionCode = $this->normalizeQuestionCode($questionCode);
        $question = $this->getQuestionOrFail($questionCode);
        $this->assertQuestionLagnaAvailable($lagnaCode);

        $lords = DB::table('music_question_raga_rules')
            ->where('lagna_code', $lagnaCode)
            ->where('question_code', $questionCode)
            ->select('lord_planet')
            ->distinct()
            ->pluck('lord_planet')
            ->map(fn ($v) => strtolower(trim((string) $v)))
            ->values()
            ->all();

        if (count($lords) === 0) {
            throw ValidationException::withMessages([
                'question_code' => ['No question recommendation mapping was found for the selected Lagnam and question.'],
            ]);
        }
        if (count($lords) > 1) {
            throw ValidationException::withMessages([
                'question_code' => ['Data configuration error: multiple ruling planets are mapped for this Lagnam and question.'],
            ]);
        }

        $lordPlanet = $lords[0];
        $this->assertPlanet($lordPlanet, 'lord_planet');

        return [
            'lagna_code' => $lagnaCode,
            'question_code' => $questionCode,
            'question_ta' => $question['question_ta'],
            'category' => $question['category'],
            'related_house' => $question['related_house'],
            'lord_planet' => $lordPlanet,
            'lord_planet_label' => ucfirst($lordPlanet),
        ];
    }

    public function recommendDashaBhukti(array $input): array
    {
        $lagnaCode = $this->normalizeLagnaCode($input['lagna_code'] ?? '');
        $dashaLord = $this->normalizePlanet($input['dasha_lord'] ?? '', 'dasha_lord');
        $bhuktiLord = $this->normalizePlanet($input['bhukti_lord'] ?? '', 'bhukti_lord');
        $dashaHouse = $this->normalizeHouse($input['dasha_house'] ?? null, 'dasha_house');
        $bhuktiHouse = $this->normalizeHouse($input['bhukti_house'] ?? null, 'bhukti_house');

        $this->assertLagnaExists($lagnaCode);

        if ($dashaLord === $bhuktiLord && $dashaHouse !== $bhuktiHouse) {
            throw ValidationException::withMessages([
                'bhukti_house' => ['When Dasha and Bhukti planets are the same, their natal house positions must also be the same.'],
            ]);
        }

        if (!DB::table('music_dasha_bhukti_rules')->where('lagna_code', $lagnaCode)->exists()) {
            throw ValidationException::withMessages([
                'lagna_code' => ['Recommendation data for this Lagnam is not yet available.'],
            ]);
        }

        $rule = DB::table('music_dasha_bhukti_rules')
            ->where('lagna_code', $lagnaCode)
            ->where('dasha_lord', $dashaLord)
            ->where('dasha_house', $dashaHouse)
            ->where('bhukti_lord', $bhuktiLord)
            ->where('bhukti_house', $bhuktiHouse)
            ->first();

        if (!$rule) {
            return [
                'found' => false,
                'recommendation_type' => 'dasha_bhukti',
                'message' => 'No exact matching recommendation rule was found for the selected inputs.',
                'input' => [
                    'lagna_code' => $lagnaCode,
                    'dasha_lord' => $dashaLord,
                    'dasha_house' => $dashaHouse,
                    'bhukti_lord' => $bhuktiLord,
                    'bhukti_house' => $bhuktiHouse,
                ],
            ];
        }

        $ragas = $this->resolveRagas([(int) $rule->raga_1_number, (int) $rule->raga_2_number, (int) $rule->raga_3_number]);

        return [
            'found' => true,
            'recommendation_type' => 'dasha_bhukti',
            'input' => [
                'lagna_code' => $lagnaCode,
                'dasha_lord' => $dashaLord,
                'dasha_lord_label' => ucfirst($dashaLord),
                'dasha_house' => $dashaHouse,
                'bhukti_lord' => $bhuktiLord,
                'bhukti_lord_label' => ucfirst($bhuktiLord),
                'bhukti_house' => $bhuktiHouse,
            ],
            'matched_rule' => [
                'id' => (int) $rule->id,
                'source_serial' => (int) $rule->source_serial,
                'source_excel_reference' => 'Serial #' . (int) $rule->source_serial,
            ],
            'recommendations' => $ragas,
        ];
    }

    public function recommendQuestionBased(array $input): array
    {
        $lagnaCode = $this->normalizeLagnaCode($input['lagna_code'] ?? '');
        $questionCode = $this->normalizeQuestionCode($input['question_code'] ?? '');
        $lordHouse = $this->normalizeHouse($input['lord_house'] ?? null, 'lord_house');

        $this->assertLagnaExists($lagnaCode);
        $question = $this->getQuestionOrFail($questionCode);
        $context = $this->questionContext($lagnaCode, $questionCode); // verifies lord mapping server-side

        $rule = DB::table('music_question_raga_rules')
            ->where('lagna_code', $lagnaCode)
            ->where('question_code', $questionCode)
            ->where('lord_planet', $context['lord_planet'])
            ->where('lord_house', $lordHouse)
            ->first();

        if (!$rule) {
            return [
                'found' => false,
                'recommendation_type' => 'question',
                'message' => 'No exact matching recommendation rule was found for the selected inputs.',
                'input' => [
                    'lagna_code' => $lagnaCode,
                    'question_code' => $questionCode,
                    'question_ta' => $question['question_ta'],
                    'related_house' => $question['related_house'],
                    'lord_planet' => $context['lord_planet'],
                    'lord_planet_label' => $context['lord_planet_label'],
                    'lord_house' => $lordHouse,
                ],
            ];
        }

        $ragas = $this->resolveRagas([(int) $rule->raga_1_number, (int) $rule->raga_2_number, (int) $rule->raga_3_number]);

        return [
            'found' => true,
            'recommendation_type' => 'question',
            'input' => [
                'lagna_code' => $lagnaCode,
                'question_code' => $questionCode,
                'question_ta' => $question['question_ta'],
                'category' => $question['category'],
                'related_house' => $question['related_house'],
                'lord_planet' => $context['lord_planet'],
                'lord_planet_label' => $context['lord_planet_label'],
                'lord_house' => $lordHouse,
            ],
            'matched_rule' => [
                'id' => (int) $rule->id,
                'source_excel_row' => (int) $rule->source_excel_row,
                'source_excel_reference' => 'Excel row ' . (int) $rule->source_excel_row,
            ],
            'recommendations' => $ragas,
        ];
    }

    private function resolveRagas(array $numbers): array
    {
        $rows = DB::table('music_melakarta_ragas')
            ->whereIn('raga_number', array_values(array_unique($numbers)))
            ->get(['raga_number', 'raga_name_ta'])
            ->keyBy(fn ($r) => (int) $r->raga_number);

        $out = [];
        foreach (array_values($numbers) as $index => $number) {
            $row = $rows->get((int) $number);
            if (!$row) {
                throw ValidationException::withMessages([
                    'recommendation' => ["Mapped raga number {$number} was not found in music_melakarta_ragas."],
                ]);
            }
            $out[] = [
                'position' => $index + 1,
                'raga_number' => (int) $row->raga_number,
                'raga_name_ta' => (string) $row->raga_name_ta,
            ];
        }

        return $out; // preserves order and duplicates
    }

    private function normalizeLagnaCode(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '' || !preg_match('/^[a-z]{3,30}$/', $value)) {
            throw ValidationException::withMessages(['lagna_code' => ['Select a valid Lagnam.']]);
        }
        return $value;
    }

    private function normalizeQuestionCode(string $value): string
    {
        $value = strtoupper(trim($value));
        if ($value === '' || !preg_match('/^Q([1-9]|10)$/', $value)) {
            throw ValidationException::withMessages(['question_code' => ['Select a valid question.']]);
        }
        return $value;
    }

    private function normalizePlanet(string $value, string $field): string
    {
        $value = strtolower(trim($value));
        $this->assertPlanet($value, $field);
        return $value;
    }

    private function assertPlanet(string $value, string $field): void
    {
        if (!in_array($value, self::PLANETS, true)) {
            throw ValidationException::withMessages([$field => ['Select a valid planet.']]);
        }
    }

    private function normalizeHouse(mixed $value, string $field): int
    {
        if (is_int($value)) {
            $house = $value;
        } elseif (is_string($value) && preg_match('/^(?:[1-9]|1[0-2])$/', trim($value))) {
            $house = (int) trim($value);
        } else {
            throw ValidationException::withMessages([$field => ['House position must be an integer from 1 to 12.']]);
        }

        if ($house < 1 || $house > 12) {
            throw ValidationException::withMessages([$field => ['House position must be an integer from 1 to 12.']]);
        }

        return $house;
    }

    private function assertLagnaExists(string $lagnaCode): void
    {
        $exists = DB::table('music_rasis')->where('rasi_code', $lagnaCode)->exists();
        if (!$exists) {
            throw ValidationException::withMessages(['lagna_code' => ['Selected Lagnam was not found.']]);
        }
    }

    private function assertQuestionLagnaAvailable(string $lagnaCode): void
    {
        $exists = DB::table('music_question_raga_rules')->where('lagna_code', $lagnaCode)->exists();
        if (!$exists) {
            throw ValidationException::withMessages(['lagna_code' => ['Recommendation data for this Lagnam is not yet available.']]);
        }
    }

    private function getQuestionOrFail(string $questionCode): array
    {
        $q = DB::table('music_question_master')->where('question_code', $questionCode)->first();
        if (!$q) {
            throw ValidationException::withMessages(['question_code' => ['Selected question was not found.']]);
        }
        return [
            'question_code' => (string) $q->question_code,
            'display_order' => (int) $q->display_order,
            'category' => (string) $q->category,
            'question_ta' => (string) $q->question_ta,
            'related_house' => (int) $q->related_house,
        ];
    }
}
