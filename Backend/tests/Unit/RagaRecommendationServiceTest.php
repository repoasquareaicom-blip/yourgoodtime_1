<?php

namespace Tests\Unit;

use App\Services\RagaRecommendationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RagaRecommendationServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::clearResolvedInstance('db');
        parent::tearDown();
    }

    public function test_dasha_bhukti_sample_returns_ordered_ragas_with_duplicates_and_source_serial(): void
    {
        DB::swap(new RagaRecommendationFakeDb([
            'music_rasis' => [(object) ['rasi_code' => 'mesham']],
            'music_dasha_bhukti_rules' => [
                (object) [
                    'id' => 35763,
                    'lagna_code' => 'mesham',
                    'dasha_lord' => 'mars',
                    'dasha_house' => 4,
                    'bhukti_lord' => 'saturn',
                    'bhukti_house' => 9,
                    'raga_1_number' => 15,
                    'raga_2_number' => 20,
                    'raga_3_number' => 15,
                    'source_serial' => 393,
                ],
            ],
            'music_melakarta_ragas' => [
                (object) ['raga_number' => 15, 'raga_name_ta' => 'மாயாமாளவகௌளை'],
                (object) ['raga_number' => 20, 'raga_name_ta' => 'மாலவஸ்ரீ'],
            ],
        ]));

        $result = app(RagaRecommendationService::class)->recommendDashaBhukti([
            'lagna_code' => 'mesham',
            'dasha_lord' => 'Mars',
            'dasha_house' => 4,
            'bhukti_lord' => 'Saturn',
            'bhukti_house' => 9,
        ]);

        $this->assertTrue($result['found']);
        $this->assertSame([15, 20, 15], array_column($result['recommendations'], 'raga_number'));
        $this->assertSame('மாயாமாளவகௌளை', $result['recommendations'][0]['raga_name_ta']);
        $this->assertSame('மாயாமாளவகௌளை', $result['recommendations'][2]['raga_name_ta']);
        $this->assertSame(35763, $result['matched_rule']['id']);
        $this->assertSame(393, $result['matched_rule']['source_serial']);
    }

    public function test_question_sample_resolves_server_side_lord_and_returns_ordered_ragas(): void
    {
        DB::swap(new RagaRecommendationFakeDb([
            'music_rasis' => [(object) ['rasi_code' => 'mesham']],
            'music_question_master' => [
                (object) [
                    'question_code' => 'Q1',
                    'display_order' => 1,
                    'category' => 'Personal',
                    'question_ta' => 'எனக்கு எப்போது திருமணம் நடக்கும்?',
                    'related_house' => 7,
                ],
            ],
            'music_question_raga_rules' => [
                (object) [
                    'id' => 4818,
                    'lagna_code' => 'mesham',
                    'question_code' => 'Q1',
                    'lord_planet' => 'venus',
                    'lord_house' => 4,
                    'raga_1_number' => 28,
                    'raga_2_number' => 22,
                    'raga_3_number' => 27,
                    'source_excel_row' => 5,
                ],
            ],
            'music_melakarta_ragas' => [
                (object) ['raga_number' => 28, 'raga_name_ta' => 'ஹரிகாம்போஜி'],
                (object) ['raga_number' => 22, 'raga_name_ta' => 'கரஹரப்ரியா'],
                (object) ['raga_number' => 27, 'raga_name_ta' => 'சரங்கி'],
            ],
        ]));

        $service = app(RagaRecommendationService::class);
        $context = $service->questionContext('mesham', 'Q1');
        $this->assertSame(7, $context['related_house']);
        $this->assertSame('venus', $context['lord_planet']);

        $result = $service->recommendQuestionBased([
            'lagna_code' => 'mesham',
            'question_code' => 'Q1',
            'lord_house' => 4,
        ]);

        $this->assertTrue($result['found']);
        $this->assertSame([28, 22, 27], array_column($result['recommendations'], 'raga_number'));
        $this->assertSame('venus', $result['input']['lord_planet']);
        $this->assertSame(4818, $result['matched_rule']['id']);
        $this->assertSame(5, $result['matched_rule']['source_excel_row']);
    }

    public function test_invalid_house_and_same_planet_conflict_are_rejected(): void
    {
        DB::swap(new RagaRecommendationFakeDb([
            'music_rasis' => [(object) ['rasi_code' => 'mesham']],
            'music_dasha_bhukti_rules' => [],
        ]));

        $service = app(RagaRecommendationService::class);

        try {
            $service->recommendDashaBhukti([
                'lagna_code' => 'mesham', 'dasha_lord' => 'mars', 'dasha_house' => 13,
                'bhukti_lord' => 'saturn', 'bhukti_house' => 9,
            ]);
            $this->fail('Expected invalid house to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('dasha_house', $e->errors());
        }

        try {
            $service->recommendDashaBhukti([
                'lagna_code' => 'mesham', 'dasha_lord' => 'mars', 'dasha_house' => 4,
                'bhukti_lord' => 'mars', 'bhukti_house' => 9,
            ]);
            $this->fail('Expected same planet with different houses to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('bhukti_house', $e->errors());
        }
    }

    public function test_missing_dasha_dataset_and_inconsistent_question_lords_are_reported(): void
    {
        DB::swap(new RagaRecommendationFakeDb([
            'music_rasis' => [(object) ['rasi_code' => 'mesham'], (object) ['rasi_code' => 'rishabam']],
            'music_dasha_bhukti_rules' => [(object) ['lagna_code' => 'mesham']],
            'music_question_master' => [
                (object) ['question_code' => 'Q1', 'display_order' => 1, 'category' => 'Personal', 'question_ta' => 'q', 'related_house' => 7],
            ],
            'music_question_raga_rules' => [
                (object) ['lagna_code' => 'mesham', 'question_code' => 'Q1', 'lord_planet' => 'venus'],
                (object) ['lagna_code' => 'mesham', 'question_code' => 'Q1', 'lord_planet' => 'mars'],
            ],
        ]));

        $service = app(RagaRecommendationService::class);

        try {
            $service->recommendDashaBhukti([
                'lagna_code' => 'rishabam', 'dasha_lord' => 'mars', 'dasha_house' => 4,
                'bhukti_lord' => 'saturn', 'bhukti_house' => 9,
            ]);
            $this->fail('Expected unavailable Lagnam dataset to be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not yet available', (string) collect($e->errors())->flatten()->first());
        }

        try {
            $service->questionContext('mesham', 'Q1');
            $this->fail('Expected inconsistent ruling planets to be reported.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Data configuration error', (string) collect($e->errors())->flatten()->first());
        }
    }
}

/**
 * In-memory fixture double for the read-only query builder used by RagaRecommendationService.
 * No database connection is opened.
 */
final class RagaRecommendationFakeDb implements \Illuminate\Database\ConnectionResolverInterface
{
    public function __construct(private array $tables)
    {
    }

    public function table(string $name): RagaRecommendationFakeQuery
    {
        return new RagaRecommendationFakeQuery($this->tables[$name] ?? []);
    }

    public function connection($name = null)
    {
        return $this;
    }

    public function getDefaultConnection()
    {
        return 'sqlite';
    }

    public function setDefaultConnection($name)
    {
    }

    public function getTablePrefix(): string
    {
        return '';
    }
}

final class RagaRecommendationFakeQuery
{
    private array $wheres = [];
    private array $whereIns = [];
    private bool $distinct = false;
    private array $columns = [];
    private ?string $orderColumn = null;

    public function __construct(private array $rows)
    {
    }

    public function where(string $column, mixed $operator, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        $this->wheres[] = [$column, $operator, $value];
        return $this;
    }

    public function whereIn(string $column, array $values): self
    {
        $this->whereIns[] = [$column, $values];
        return $this;
    }

    public function select(...$columns): self
    {
        $this->columns = $columns;
        return $this;
    }

    public function distinct(): self
    {
        $this->distinct = true;
        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->orderColumn = $column;
        return $this;
    }

    public function get(): Collection
    {
        return new Collection(array_map(fn ($row) => $this->project($row), $this->filteredRows()));
    }

    public function first(): ?object
    {
        $rows = $this->filteredRows();
        return isset($rows[0]) ? $this->project($rows[0]) : null;
    }

    public function exists(): bool
    {
        return count($this->filteredRows()) > 0;
    }

    public function count(): int
    {
        return count($this->filteredRows());
    }

    public function pluck(string $column): Collection
    {
        $values = array_map(fn ($row) => $row->{$column}, $this->filteredRows());
        if ($this->distinct) {
            $values = array_values(array_unique($values));
        }
        return new Collection($values);
    }

    private function filteredRows(): array
    {
        $rows = array_values(array_filter($this->rows, function ($row): bool {
            foreach ($this->wheres as [$column, $operator, $value]) {
                $actual = $row->{$column} ?? null;
                if ($operator === '=' && (string) $actual !== (string) $value) {
                    return false;
                }
            }
            foreach ($this->whereIns as [$column, $values]) {
                if (!in_array($row->{$column} ?? null, $values, true)) {
                    return false;
                }
            }
            return true;
        }));

        if ($this->orderColumn !== null) {
            usort($rows, fn ($a, $b) => strcmp((string) ($a->{$this->orderColumn} ?? ''), (string) ($b->{$this->orderColumn} ?? '')));
        }

        return $rows;
    }

    private function project(object $row): object
    {
        if (empty($this->columns)) {
            return $row;
        }
        $out = new \stdClass();
        foreach ($this->columns as $column) {
            $out->{$column} = $row->{$column} ?? null;
        }
        return $out;
    }
}
