<?php

namespace App\Services\Questions;

use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Simulation;
use App\Models\User;
use App\Support\QuestionTaxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Sorteia questões do banco central para simulados de alunos e professores. */
class SimulationBuilder
{
    public function __construct(protected QuestionSearch $search) {}

    /**
     * @param  array<int, array{filters: array<string, mixed>, quantity: int}>  $blocks
     * @param  array{pool?: string, favorites?: bool, random?: bool}  $options
     *                                                                         pool: '' (todas), 'nao-resolvidas' ou 'errei'
     * @param  array<int, int>  $exclude  questões que já estão no simulado
     * @return array{ids: array<int, int>, blocks: array<int, array{requested: int, found: int}>}
     */
    public function draw(User $user, array $blocks, array $options = [], array $exclude = []): array
    {
        $ids = [];
        $signatures = [];
        $result = [];

        foreach ($blocks as $index => $block) {
            $found = $this->drawBlock($user, QuestionFilters::from($block['filters']), $block['quantity'], $options, [...$exclude, ...$ids], $signatures);
            $ids = [...$ids, ...$found];
            $result[$index] = ['requested' => $block['quantity'], 'found' => count($found)];
        }

        return ['ids' => $ids, 'blocks' => $result];
    }

    /** @return Builder<Question> */
    public function pool(User $user, QuestionFilters $filters, array $options = []): Builder
    {
        $query = $this->search->query($user, $filters)->gradable();
        $pool = $options['pool'] ?? '';

        if (in_array($pool, ['nao-resolvidas', 'errei'], true)) {
            $query->where(function (Builder $query) use ($user, $pool, $options): void {
                $query->where(fn (Builder $query) => $this->search->applySituation($query, $user, $pool));

                if ($options['favorites'] ?? false) {
                    $query->orWhere(fn (Builder $query) => $this->search->applySituation($query, $user, 'favoritas'));
                }
            });
        }

        return $query;
    }

    /**
     * Cria um simulado do aluno a partir de uma lista pronta de questões.
     *
     * @param  array<int, int>  $questionIds
     */
    public function createFromIds(User $user, string $title, array $questionIds, array $attributes = []): Simulation
    {
        return DB::transaction(function () use ($user, $title, $questionIds, $attributes): Simulation {
            $simulation = Simulation::query()->create(array_merge([
                'user_id' => $user->id,
                'kind' => 'student',
                'title' => mb_substr($title, 0, 150),
            ], $attributes));
            $simulation->syncQuestions(array_slice($questionIds, 0, Simulation::MAX_QUESTIONS));

            return $simulation;
        });
    }

    /**
     * @param  array<string, array<int, string>>  $signatures  questões já sorteadas, por hash do enunciado
     * @return array<int, int>
     */
    protected function drawBlock(User $user, QuestionFilters $filters, int $quantity, array $options, array $exclude, array &$signatures): array
    {
        $picked = [];
        $rejected = [];

        // Repete só quando cópias da mesma questão (cadastradas em cadernos diferentes) são descartadas.
        while (count($picked) < $quantity) {
            $query = $this->pool($user, $filters, $options)
                ->whereNotIn('questions.id', [...$exclude, ...$picked, ...$rejected]);

            if ($options['favorites'] ?? false) {
                $query->orderByRaw('case when exists (select 1 from question_user_states s where s.question_id = questions.id and s.user_id = ? and s.is_favorite = ?) then 0 else 1 end', [$user->id, true]);
            }

            ($options['random'] ?? true) ? $query->inRandomOrder() : $query->orderByDesc('questions.id');
            $rows = $query->limit($quantity - count($picked))->toBase()->get(['questions.id', 'questions.content_hash']);

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $signature = $this->signature($row->id);

                if (in_array($signature, $signatures[$row->content_hash] ?? [], true)) {
                    $rejected[] = $row->id;

                    continue;
                }

                $signatures[$row->content_hash][] = $signature;
                $picked[] = $row->id;
            }
        }

        return $picked;
    }

    /** Enunciados genéricos ("Assinale a correta") se repetem; as alternativas diferenciam. */
    protected function signature(int $questionId): string
    {
        return QuestionOption::query()->where('question_id', $questionId)->pluck('text')
            ->map(fn (string $text) => QuestionTaxonomy::key(strip_tags($text)))
            ->sort()->implode('|');
    }
}
