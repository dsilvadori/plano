<?php

namespace App\Services\Questions;

use Illuminate\Support\Str;

/** Filtros do banco de questões, normalizados a partir da URL, de um filtro salvo ou de um simulado. */
class QuestionFilters
{
    /** Filtro => coluna indexada em questions. */
    public const TERMS = [
        'materia' => 'subject_id',
        'assunto' => 'topic_id',
        'subassunto' => 'subtopic_id',
        'banca' => 'board_id',
        'instituicao' => 'institution_id',
        'concurso' => 'exam_id',
        'cargo' => 'position_id',
        'formacao' => 'formation_id',
        'atuacao' => 'practice_id',
        'ano' => 'effective_year',
    ];

    public const LABELS = [
        'materia' => 'Matéria',
        'assunto' => 'Assunto',
        'banca' => 'Banca',
        'instituicao' => 'Instituição ou órgão',
        'ano' => 'Ano',
        'cargo' => 'Cargo',
        'escolaridade' => 'Escolaridade',
        'dificuldade' => 'Dificuldade',
        'subassunto' => 'Subassunto',
        'concurso' => 'Concurso',
        'formacao' => 'Área de formação',
        'atuacao' => 'Área de atuação',
        'modalidade' => 'Modalidade',
    ];

    public const SIMPLE = ['materia', 'assunto', 'banca', 'instituicao', 'ano', 'cargo', 'escolaridade', 'dificuldade'];

    public const MODALITIES = ['multipla-escolha' => 'Múltipla escolha', 'certo-errado' => 'Certo ou errado'];

    public const SITUATIONS = [
        'todas' => 'Todas',
        'resolvidas' => 'Resolvidas',
        'nao-resolvidas' => 'Não resolvidas',
        'acertei' => 'Acertei',
        'errei' => 'Errei',
        'favoritas' => 'Favoritas',
        'revisar' => 'Marcadas para revisão',
    ];

    public const EXCLUDES = [
        'ineditas' => 'Inéditas (autorais)',
        'anuladas' => 'Anuladas',
        'desatualizadas' => 'Desatualizadas',
        'resolvidas' => 'Já resolvidas',
        'simulados' => 'Dos meus simulados',
        'cadernos' => 'Dos meus cadernos',
    ];

    public const REQUIRES = [
        'gabarito-comentado' => 'Gabarito comentado',
        'aula' => 'Aula relacionada',
        'comentario-professor' => 'Comentário do professor',
        'anotacoes' => 'Minhas anotações',
    ];

    public const DEFAULT_EXCLUDES = ['anuladas', 'desatualizadas'];

    /** @param  array<string, mixed>  $values */
    protected function __construct(public readonly array $values) {}

    public static function from(array $input): self
    {
        $list = function (string $key) use ($input): array {
            $value = $input[$key] ?? [];

            return collect(is_array($value) ? $value : [$value])
                ->filter(fn ($item) => is_scalar($item) && $item !== '')
                ->map(fn ($item) => (string) $item)
                ->unique()->take(200)->values()->all();
        };

        $values = ['q' => is_scalar($input['q'] ?? null) ? Str::of((string) $input['q'])->squish()->limit(100, '')->value() : ''];

        foreach (array_keys(self::TERMS) as $key) {
            $values[$key] = array_map('intval', array_values(array_filter($list($key), 'ctype_digit')));
        }

        $values['escolaridade'] = array_values(array_intersect($list('escolaridade'), array_keys(QuestionIndexer::EDUCATION_LEVELS)));
        $values['dificuldade'] = array_values(array_intersect($list('dificuldade'), array_keys(QuestionIndexer::DIFFICULTIES)));
        $values['modalidade'] = array_values(array_intersect($list('modalidade'), array_keys(self::MODALITIES)));
        $values['com'] = array_values(array_intersect($list('com'), array_keys(self::REQUIRES)));
        // Sem o parâmetro valem os padrões; o formulário envia excluir[]= vazio quando tudo é desmarcado.
        $values['excluir'] = array_key_exists('excluir', $input)
            ? array_values(array_intersect($list('excluir'), array_keys(self::EXCLUDES)))
            : self::DEFAULT_EXCLUDES;
        $situation = is_scalar($input['situacao'] ?? null) ? (string) $input['situacao'] : '';
        $values['situacao'] = isset(self::SITUATIONS[$situation]) ? $situation : 'todas';

        // Banca oculta (config questions.show_exam_board): ignora o filtro vindo da URL.
        if (! config('questions.show_exam_board')) {
            $values['banca'] = [];
        }

        return new self($values);
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    /** Parâmetros de URL, só com o que difere do padrão. */
    public function toQuery(): array
    {
        $query = array_filter($this->values, fn ($value) => $value !== [] && $value !== '');

        if ($query['situacao'] === 'todas') {
            unset($query['situacao']);
        }

        $excludes = $this->values['excluir'];

        if (collect($excludes)->sort()->values()->all() === collect(self::DEFAULT_EXCLUDES)->sort()->values()->all()) {
            unset($query['excluir']);
        } elseif ($excludes === []) {
            $query['excluir'] = [''];
        }

        return $query;
    }

    public function usesAdvanced(): bool
    {
        return array_diff(array_keys($this->toQuery()), ['q', 'situacao', ...self::SIMPLE]) !== [];
    }
}
