<?php

namespace App\Services\Questions;

use App\Models\Question;
use App\Models\QuestionTerm;
use App\Models\User;
use App\Support\QuestionTaxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Consulta única do banco central, usada pelo treinamento, pelos simulados e pelos cadernos. */
class QuestionSearch
{
    /** Palavras que o índice FULLTEXT do InnoDB ignora; vão para o LIKE. */
    protected const STOPWORDS = ['about', 'from', 'that', 'this', 'what', 'when', 'where', 'will', 'with'];

    /** @return Builder<Question> */
    public function query(User $user, QuestionFilters $filters): Builder
    {
        $query = Question::query()->available();

        foreach (QuestionFilters::TERMS as $key => $column) {
            $this->whereAny($query, $column, $filters->get($key));
        }

        $this->whereAny($query, 'education_level', $filters->get('escolaridade'));
        $this->whereAny($query, 'difficulty', $filters->get('dificuldade'));
        $this->whereAny($query, 'type', array_map(
            fn (string $modality) => $modality === 'certo-errado' ? 'true_false' : 'multiple_choice',
            $filters->get('modalidade'),
        ));
        $this->applyKeyword($query, $filters->get('q'));
        $this->applySituation($query, $user, $filters->get('situacao'));

        foreach ($filters->get('excluir') as $exclude) {
            match ($exclude) {
                'ineditas' => $query->where(fn (Builder $query) => $query->whereNull('questions.origin')->orWhere('questions.origin', '!=', 'authored')),
                'anuladas' => $query->where('questions.is_annulled', false),
                'desatualizadas' => $query->where('questions.is_outdated', false),
                'resolvidas' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->whereNotNull('last_is_correct'), not: true),
                'simulados' => $query
                    ->whereNotExists(fn (QueryBuilder $sub) => $sub->from('simulation_question')
                        ->join('simulations', 'simulations.id', '=', 'simulation_question.simulation_id')
                        ->whereColumn('simulation_question.question_id', 'questions.id')
                        ->where('simulations.user_id', $user->id)
                        ->where('simulations.kind', 'student')
                        ->whereNull('simulations.deleted_at'))
                    ->whereNotExists(fn (QueryBuilder $sub) => $sub->from('simulation_attempt_questions')
                        ->join('simulation_attempts', 'simulation_attempts.id', '=', 'simulation_attempt_questions.simulation_attempt_id')
                        ->whereColumn('simulation_attempt_questions.question_id', 'questions.id')
                        ->where('simulation_attempts.user_id', $user->id)),
                'cadernos' => $query->whereNotExists(fn (QueryBuilder $sub) => $sub->from('question_notebook_items')
                    ->join('question_notebooks', 'question_notebooks.id', '=', 'question_notebook_items.question_notebook_id')
                    ->whereColumn('question_notebook_items.question_id', 'questions.id')
                    ->where('question_notebooks.user_id', $user->id)),
            };
        }

        foreach ($filters->get('com') as $requirement) {
            match ($requirement) {
                'gabarito-comentado' => $query->whereNotNull('questions.commentary')->where('questions.commentary', '!=', ''),
                'comentario-professor' => $query->whereNotNull('questions.teacher_commentary')->where('questions.teacher_commentary', '!=', ''),
                'aula' => $query->whereIn('questions.question_bank_id', DB::table('question_bank_lesson')->select('question_bank_id')),
                'anotacoes' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->whereNotNull('note')),
            };
        }

        return $query;
    }

    public function applySituation(Builder $query, User $user, string $situation): void
    {
        match ($situation) {
            'resolvidas' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->whereNotNull('last_is_correct')),
            'nao-resolvidas' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->whereNotNull('last_is_correct'), not: true),
            'acertei' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->where('last_is_correct', true)),
            'errei' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->where('last_is_correct', false)),
            'favoritas' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->where('is_favorite', true)),
            'revisar' => $this->whereState($query, $user, fn (QueryBuilder $state) => $state->where('is_marked', true)),
            default => null,
        };
    }

    /**
     * Opções dos filtros com a quantidade de questões. Iguais para todos os alunos, por isso em cache.
     *
     * @return array<string, array<int, array{value: string, label: string, count: int, parent?: string}>>
     */
    public function facets(): array
    {
        $facets = Cache::remember(QuestionIndexer::FACETS_CACHE_KEY, now()->addMinutes(10), fn (): array => $this->buildFacets());

        if (! config('questions.show_exam_board')) {
            $facets['banca'] = [];
        }

        return $facets;
    }

    /** @return array<int, string> nomes dos filtros ativos, para o resumo da busca */
    public function summary(QuestionFilters $filters): array
    {
        $facets = $this->facets();
        $labels = [];

        foreach (QuestionFilters::LABELS as $key => $label) {
            $selected = array_map('strval', $filters->get($key));

            if ($selected !== []) {
                $names = collect($facets[$key] ?? [])->whereIn('value', $selected)->pluck('label');
                $labels[] = $label.': '.($names->take(2)->implode(', ') ?: '—').($names->count() > 2 ? ' +'.($names->count() - 2) : '');
            }
        }

        if ($filters->get('q') !== '') {
            array_unshift($labels, '"'.$filters->get('q').'"');
        }

        if ($filters->get('situacao') !== 'todas') {
            $labels[] = QuestionFilters::SITUATIONS[$filters->get('situacao')];
        }

        return $labels;
    }

    protected function buildFacets(): array
    {
        // Uma única leitura da tabela: agrupa por todas as classificações e soma cada uma em memória.
        $columns = [...QuestionFilters::TERMS, 'escolaridade' => 'education_level', 'dificuldade' => 'difficulty', 'modalidade' => 'type'];
        $list = implode(', ', array_map(fn (string $column) => "questions.{$column}", $columns));
        $counts = array_fill_keys(array_keys($columns), []);

        Question::query()->available()->toBase()
            ->selectRaw("{$list}, count(*) as total")
            ->groupByRaw($list)
            ->cursor()
            ->each(function (object $row) use ($columns, &$counts): void {
                foreach ($columns as $key => $column) {
                    if ($row->{$column} !== null) {
                        $counts[$key][$row->{$column}] = ($counts[$key][$row->{$column}] ?? 0) + (int) $row->total;
                    }
                }
            });

        $ids = collect($counts)->only(array_keys(QuestionFilters::TERMS))->except('ano')->flatMap(fn (array $totals) => array_keys($totals))->unique();
        $terms = $ids->chunk(1000)
            ->flatMap(fn (Collection $chunk) => QuestionTerm::query()->whereKey($chunk->all())->toBase()->get(['id', 'name', 'key', 'parent_id']))
            ->sortBy('key', SORT_NATURAL)
            ->keyBy('id');
        $facets = [];

        foreach (array_keys(QuestionFilters::TERMS) as $key) {
            $facets[$key] = $key === 'ano'
                ? collect($counts[$key])->sortKeysDesc()
                    ->map(fn (int $total, int $year) => ['value' => (string) $year, 'label' => (string) $year, 'count' => $total])
                    ->values()->all()
                : $terms->intersectByKeys($counts[$key])
                    ->map(fn (object $term) => [
                        'value' => (string) $term->id,
                        'label' => $term->name,
                        'count' => $counts[$key][$term->id],
                        'parent' => (string) $term->parent_id,
                    ])
                    ->values()->all();
        }

        $facets['escolaridade'] = $this->fixedFacet($counts['escolaridade'], QuestionIndexer::EDUCATION_LEVELS);
        $facets['dificuldade'] = $this->fixedFacet($counts['dificuldade'], QuestionIndexer::DIFFICULTIES);
        $facets['modalidade'] = $this->fixedFacet([
            'multipla-escolha' => $counts['modalidade']['multiple_choice'] ?? 0,
            'certo-errado' => $counts['modalidade']['true_false'] ?? 0,
        ], QuestionFilters::MODALITIES);

        return $facets;
    }

    protected function fixedFacet(array $counts, array $labels): array
    {
        return collect($labels)
            ->filter(fn (string $label, string $value) => ($counts[$value] ?? 0) > 0)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label, 'count' => $counts[$value]])
            ->values()->all();
    }

    protected function whereAny(Builder $query, string $column, array $values): void
    {
        if ($values !== []) {
            $query->whereIn("questions.{$column}", $values);
        }
    }

    protected function whereState(Builder $query, User $user, callable $condition, bool $not = false): void
    {
        $query->whereExists(function (QueryBuilder $state) use ($user, $condition): void {
            $state->from('question_user_states')
                ->whereColumn('question_user_states.question_id', 'questions.id')
                ->where('question_user_states.user_id', $user->id);
            $condition($state);
        }, 'and', $not);
    }

    protected function applyKeyword(Builder $query, string $keyword): void
    {
        if (preg_match('/^#?(\d+)$/', $keyword, $match)) {
            // "#123" ou "123": número de identificação (ou o número citado no texto).
            $query->where(fn (Builder $query) => $query
                ->where('questions.id', (int) $match[1])
                ->when(! str_starts_with($keyword, '#'), fn (Builder $query) => $query->orWhere('questions.search_text', 'like', '%'.$match[1].'%')));

            return;
        }

        $terms = collect(explode(' ', QuestionTaxonomy::key($keyword)))->filter(fn (string $term) => strlen($term) >= 2)->unique();
        $fullText = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? $terms->filter(fn (string $term) => strlen($term) >= 4 && ! in_array($term, self::STOPWORDS, true))
            : collect();

        if ($fullText->isNotEmpty()) {
            $query->whereFullText('questions.search_text', $fullText->map(fn (string $term) => "+{$term}*")->implode(' '), ['mode' => 'boolean']);
        }

        $terms->diff($fullText)->each(fn (string $term) => $query->where('questions.search_text', 'like', "%{$term}%"));
    }
}
