<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionBank;
use App\Support\QuestionTaxonomy;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/**
 * Exporta e importa cadernos de questões em JSON.
 *
 * Formato exportado (o importador aceita o mesmo arquivo de volta):
 *
 * {
 *   "formato": "vencendo-concursos/questoes", "versao": 1, "exportado_em": "...",
 *   "cadernos": [{
 *     "titulo": "...", "banca": "VUNESP", "ano": 2024, "concurso": "...", "status": "published",
 *     "questoes": [{
 *       "numero": 1, "materia": "...", "assunto": "...", "subassunto": null,
 *       "tipo": "multipla_escolha" | "certo_errado", "enunciado": "...",
 *       "alternativas": [{"letra": "a", "texto": "..."}], "gabarito": "a" | "certo" | "errado",
 *       "comentario": "...", "dificuldade": null, "referencia": null, "status": "published",
 *       "imagens": [], "descricao_imagem": null, "posicao_imagem": "after_statement"
 *     }]
 *   }]
 * }
 *
 * Também aceita uma lista simples de questões (na raiz ou em "questoes"); cada questão pode
 * trazer "caderno", "banca", "ano" e "concurso". Sem "caderno", as questões são agrupadas em
 * cadernos por matéria e assunto. As chaves podem vir em português ou em inglês.
 *
 * A importação nunca apaga questões: atualiza as que já existem no caderno (pelo número ou,
 * sem número, pelo enunciado) e cria as novas, preservando as respostas dos alunos.
 */
class QuestionJsonTransfer
{
    public const FORMAT = 'vencendo-concursos/questoes';

    public const VERSION = 1;

    protected const TRUE_FALSE_OPTIONS = [
        ['label' => 'c', 'text' => 'Certo'],
        ['label' => 'e', 'text' => 'Errado'],
    ];

    protected const QUESTION_STATUSES = ['published', 'review', 'draft', 'archived'];

    protected const BANK_STATUSES = ['published', 'draft', 'archived'];

    /**
     * @param  iterable<int, QuestionBank>|null  $banks  null exporta todos os cadernos
     */
    public function export(?iterable $banks = null): array
    {
        $banks = $banks === null
            ? QuestionBank::query()->orderBy('title')->get()
            : new EloquentCollection(collect($banks)->all());

        $banks->loadMissing(['questions.options']);

        return [
            'formato' => self::FORMAT,
            'versao' => self::VERSION,
            'exportado_em' => now()->toIso8601String(),
            'total_cadernos' => $banks->count(),
            'total_questoes' => $banks->sum(fn (QuestionBank $bank) => $bank->questions->count()),
            'cadernos' => $banks->map(fn (QuestionBank $bank): array => [
                'titulo' => $bank->title,
                'banca' => $bank->exam_board,
                'ano' => $bank->exam_year,
                'concurso' => $bank->exam_name,
                'status' => $bank->status,
                'questoes' => $bank->questions->map(fn (Question $question): array => [
                    'numero' => $question->number,
                    'materia' => $question->subject,
                    'assunto' => $question->topic,
                    'subassunto' => $question->subtopic,
                    'tipo' => $question->type === 'true_false' ? 'certo_errado' : 'multipla_escolha',
                    'enunciado' => $question->statement,
                    'alternativas' => $question->type === 'true_false'
                        ? []
                        : $question->options->map(fn ($option): array => [
                            'letra' => $option->label,
                            'texto' => $option->text,
                        ])->values()->all(),
                    'gabarito' => $question->answer_key,
                    'comentario' => $question->commentary,
                    'dificuldade' => $question->difficulty,
                    'referencia' => $question->source_reference,
                    'status' => $question->status,
                    'imagens' => collect($question->imageUrls())
                        ->map(fn (string $url): string => $this->absoluteUrl($url))
                        ->values()
                        ->all(),
                    'descricao_imagem' => data_get($question->metadata, 'image_description'),
                    'posicao_imagem' => data_get($question->metadata, 'image_position'),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    public function exportToJson(?iterable $banks = null): string
    {
        return json_encode($this->export($banks), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function importFile(string $path, bool $publish = false): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException('Arquivo JSON não encontrado.');
        }

        return $this->importJson((string) file_get_contents($path), $publish);
    }

    public function importJson(string $json, bool $publish = false): array
    {
        try {
            $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $json), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('JSON inválido: '.$exception->getMessage());
        }

        if (! is_array($data)) {
            throw new RuntimeException('O JSON deve ser um objeto com "cadernos" ou uma lista de questões.');
        }

        return $this->import($data, $publish);
    }

    /**
     * @param  bool  $publish  publica os cadernos importados; sem isso, cadernos novos entram como rascunho
     * @return array{banks_created: int, banks_updated: int, questions_created: int, questions_updated: int, skipped: array<int, string>}
     */
    public function import(array $data, bool $publish = false): array
    {
        $banks = $this->normalizeBanks($data);

        if ($banks->isEmpty()) {
            throw new RuntimeException('Nenhuma questão encontrada no JSON. Use "cadernos" com "questoes" ou uma lista de questões.');
        }

        $summary = [
            'banks_created' => 0,
            'banks_updated' => 0,
            'questions_created' => 0,
            'questions_updated' => 0,
            'skipped' => [],
        ];

        DB::transaction(function () use ($banks, $publish, &$summary): void {
            foreach ($banks as $bankData) {
                $this->importBank($bankData, $publish, $summary);
            }
        });

        return $summary;
    }

    protected function importBank(array $bankData, bool $publish, array &$summary): void
    {
        $bank = QuestionBank::query()
            ->get(['id', 'title', 'exam_name'])
            ->first(fn (QuestionBank $bank): bool => QuestionTaxonomy::key($bank->title) === QuestionTaxonomy::key($bankData['title'])
                && QuestionTaxonomy::key($bank->exam_name) === QuestionTaxonomy::key($bankData['exam_name']));

        $attributes = array_filter([
            'exam_board' => $bankData['exam_board'],
            'exam_year' => $bankData['exam_year'],
            'exam_name' => $bankData['exam_name'],
        ], fn ($value) => filled($value));

        if ($bank) {
            $bank = QuestionBank::query()->findOrFail($bank->id);
            $bank->fill($attributes);
            $summary['banks_updated']++;
        } else {
            $bank = new QuestionBank(array_merge($attributes, [
                'title' => $bankData['title'],
                'source_type' => 'json',
                'status' => 'draft',
            ]));
            $summary['banks_created']++;
        }

        if ($publish) {
            $bank->status = 'published';
        } elseif (! $bank->exists && in_array($bankData['status'], self::BANK_STATUSES, true) && $bankData['status'] !== 'published') {
            $bank->status = $bankData['status'];
        }

        $bank->metadata = array_replace($bank->metadata ?? [], [
            'last_imported_at' => now()->toIso8601String(),
            'last_import_source' => 'json',
        ]);
        $bank->save();

        $existing = $bank->questions()->get();
        $byNumber = $existing->keyBy('number');
        $byStatement = $existing->keyBy(fn (Question $question) => $this->statementKey($question->statement));
        $nextNumber = (int) $existing->max('number') + 1;

        foreach ($bankData['questions'] as $index => $questionData) {
            $label = '"'.$bankData['title'].'", questão '.($questionData['number'] ?? '#'.($index + 1));
            $problem = $this->validationProblem($questionData);

            if ($problem !== null) {
                $summary['skipped'][] = $label.': '.$problem;

                continue;
            }

            $question = ($questionData['number'] !== null ? $byNumber->get($questionData['number']) : null)
                ?? $byStatement->get($this->statementKey($questionData['statement']));

            $number = $question?->number ?? $questionData['number'];

            if ($number === null || (! $question && $byNumber->has($number))) {
                $number = $nextNumber;
            }

            $nextNumber = max($nextNumber, $number + 1);
            $isNew = ! $question;
            $question ??= new Question(['question_bank_id' => $bank->id]);

            $question->fill([
                'number' => $number,
                'subject' => $questionData['subject'],
                'topic' => $questionData['topic'],
                'subtopic' => $questionData['subtopic'],
                'statement' => $questionData['statement'],
                'type' => $questionData['type'],
                'answer_key' => $questionData['answer_key'],
                'commentary' => $questionData['commentary'],
                'commentary_provider' => filled($questionData['commentary']) ? ($question->commentary_provider ?: 'json') : null,
                'source_reference' => $questionData['source_reference'],
                'difficulty' => $questionData['difficulty'],
                'status' => $questionData['status'],
                'metadata' => array_replace($question->metadata ?? [], array_filter([
                    'image_urls' => $questionData['image_urls'],
                    'image_description' => $questionData['image_description'],
                    'image_position' => $questionData['image_position'],
                ], fn ($value) => $value !== null)),
            ]);
            $question->save();

            $this->syncOptions($question, $questionData['options']);
            $question->syncCorrectOptionsFromAnswerKey();

            $byNumber->put($number, $question);
            $byStatement->put($this->statementKey($question->statement), $question);
            $summary[$isNew ? 'questions_created' : 'questions_updated']++;
        }
    }

    /**
     * Atualiza as alternativas pela letra, sem apagar as que continuam (respostas dos alunos apontam para elas).
     */
    protected function syncOptions(Question $question, array $options): void
    {
        $current = $question->options()->get()->keyBy('label');
        $labels = [];

        foreach ($options as $sortOrder => $option) {
            $labels[] = $option['label'];
            $model = $current->get($option['label']) ?? $question->options()->make(['label' => $option['label']]);
            $model->fill(['text' => $option['text'], 'sort_order' => $sortOrder + 1])->save();
        }

        $question->options()->whereNotIn('label', $labels)->delete();
    }

    protected function validationProblem(array $question): ?string
    {
        if (blank(strip_tags((string) $question['statement']))) {
            return 'sem enunciado';
        }

        if ($question['type'] === 'multiple_choice' && count($question['options']) < 2) {
            return 'múltipla escolha com menos de 2 alternativas';
        }

        return null;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function normalizeBanks(array $data): Collection
    {
        $banks = $this->value($data, ['cadernos', 'banks', 'bancos']);

        if (is_array($banks)) {
            return collect($banks)
                ->filter(fn ($bank) => is_array($bank))
                ->map(function (array $bank): array {
                    $defaults = $this->bankFields($bank);

                    return array_merge($defaults, [
                        'title' => $defaults['title'] ?? 'Questões importadas',
                        'questions' => collect($this->value($bank, ['questoes', 'questions']) ?? [])
                            ->filter(fn ($question) => is_array($question))
                            ->map(fn (array $question) => $this->normalizeQuestion($question))
                            ->values()
                            ->all(),
                    ]);
                })
                ->filter(fn (array $bank) => $bank['questions'] !== [])
                ->values();
        }

        $questions = array_is_list($data) ? $data : ($this->value($data, ['questoes', 'questions']) ?? []);
        $rootDefaults = array_is_list($data) ? [] : array_filter($this->bankFields($data), fn ($value) => $value !== null);

        // Lista simples: agrupa pelo caderno informado ou, sem ele, por matéria e assunto.
        return collect($questions)
            ->filter(fn ($question) => is_array($question))
            ->map(function (array $raw) use ($rootDefaults): array {
                $question = $this->normalizeQuestion($raw);
                $own = $this->bankFields($raw);
                $bank = array_merge($rootDefaults, array_filter($own, fn ($value) => $value !== null));
                $bank['title'] = $this->stringValue($raw, ['caderno', 'bank', 'banco', 'titulo_caderno', 'bank_title'])
                    ?? ($rootDefaults['title'] ?? null)
                    ?? (collect([$question['subject'], $question['topic']])->filter()->implode(' - ') ?: 'Questões importadas');
                $bank += ['exam_board' => null, 'exam_year' => null, 'exam_name' => null, 'status' => null];

                return ['bank' => $bank, 'question' => $question];
            })
            ->groupBy(fn (array $row) => implode('|', [
                QuestionTaxonomy::key($row['bank']['title']),
                QuestionTaxonomy::key($row['bank']['exam_name']),
                QuestionTaxonomy::key($row['bank']['exam_board']),
            ]))
            ->map(fn (Collection $rows): array => array_merge($rows->first()['bank'], [
                'questions' => $rows->pluck('question')->values()->all(),
            ]))
            ->values();
    }

    protected function bankFields(array $data): array
    {
        $year = $this->stringValue($data, ['ano', 'year', 'exam_year']);

        return [
            'title' => $this->stringValue($data, ['titulo', 'title', 'caderno', 'nome']),
            'exam_board' => $this->stringValue($data, ['banca', 'exam_board', 'board']),
            'exam_year' => $year !== null && preg_match('/^\d{4}$/', $year) ? (int) $year : null,
            'exam_name' => $this->stringValue($data, ['concurso', 'exam_name', 'exam', 'orgao']),
            'status' => $this->stringValue($data, ['status']),
        ];
    }

    protected function normalizeQuestion(array $raw): array
    {
        $options = $this->normalizeOptions($this->value($raw, ['alternativas', 'options', 'opcoes']) ?? []);
        $rawAnswer = $this->stringValue($raw, ['gabarito', 'answer_key', 'resposta', 'answer', 'correta']);
        $type = $this->questionType($this->stringValue($raw, ['tipo', 'type', 'modalidade']), $options, $rawAnswer);
        $answerKey = $type === 'true_false'
            ? $this->trueFalseAnswer($rawAnswer)
            : $this->multipleChoiceAnswer($rawAnswer, $options);
        $status = $this->stringValue($raw, ['status']);
        $status = in_array($status, self::QUESTION_STATUSES, true) ? $status : 'published';
        $number = $this->stringValue($raw, ['numero', 'number', 'n']);
        $images = $this->value($raw, ['imagens', 'image_urls', 'images']);
        $position = $this->stringValue($raw, ['posicao_imagem', 'image_position']);

        return [
            'number' => $number !== null && ctype_digit($number) && (int) $number > 0 ? (int) $number : null,
            'subject' => $this->stringValue($raw, ['materia', 'disciplina', 'subject']),
            'topic' => $this->stringValue($raw, ['assunto', 'topic']),
            'subtopic' => $this->stringValue($raw, ['subassunto', 'subtopic']),
            'statement' => $this->stringValue($raw, ['enunciado', 'statement', 'pergunta', 'question']),
            'type' => $type,
            'options' => $type === 'true_false' ? self::TRUE_FALSE_OPTIONS : $options,
            'answer_key' => $answerKey,
            'commentary' => $this->stringValue($raw, ['comentario', 'commentary', 'explicacao', 'explanation']),
            'difficulty' => $this->stringValue($raw, ['dificuldade', 'difficulty']),
            'source_reference' => $this->stringValue($raw, ['referencia', 'source_reference', 'fonte']),
            // Sem gabarito a questão não pode ir para o aluno.
            'status' => $answerKey === null && $status === 'published' ? 'review' : $status,
            'image_urls' => is_array($images) ? array_values(array_filter($images, 'is_string')) : (is_string($images) && $images !== '' ? [$images] : null),
            'image_description' => $this->stringValue($raw, ['descricao_imagem', 'image_description']),
            'image_position' => in_array($position, ['before_statement', 'after_statement'], true) ? $position : null,
        ];
    }

    /**
     * Aceita [{"letra": "a", "texto": "..."}], {"a": "...", "b": "..."} ou ["...", "..."].
     */
    protected function normalizeOptions(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }

        $letters = ['a', 'b', 'c', 'd', 'e'];
        $used = [];

        return collect($options)
            ->map(function ($option, $key): ?array {
                if (is_array($option)) {
                    return [
                        'label' => $this->stringValue($option, ['letra', 'label', 'alternativa', 'letter']),
                        'text' => $this->stringValue($option, ['texto', 'text', 'conteudo']),
                    ];
                }

                return is_scalar($option) ? ['label' => is_string($key) ? $key : null, 'text' => trim((string) $option)] : null;
            })
            ->filter(fn (?array $option) => $option !== null && filled($option['text']))
            ->map(function (array $option) use ($letters, &$used): ?array {
                $label = Str::of((string) $option['label'])->lower()->ascii()->replaceMatches('/[^a-z]/', '')->value();

                if (! in_array($label, $letters, true) || in_array($label, $used, true)) {
                    $label = collect($letters)->first(fn (string $letter) => ! in_array($letter, $used, true));
                }

                if (! is_string($label)) {
                    return null;
                }

                $used[] = $label;

                return ['label' => $label, 'text' => $option['text']];
            })
            ->filter()
            ->values()
            ->all();
    }

    protected function questionType(?string $declared, array $options, ?string $rawAnswer): string
    {
        $declared = Str::of((string) $declared)->lower()->ascii()->replaceMatches('/[^a-z]+/', ' ')->squish()->value();

        if (in_array($declared, ['certo errado', 'c e', 'ce', 'true false', 'verdadeiro falso', 'v f', 'vf'], true)) {
            return 'true_false';
        }

        if ($options === [] && $this->trueFalseAnswer($rawAnswer) !== null) {
            return 'true_false';
        }

        return 'multiple_choice';
    }

    protected function trueFalseAnswer(?string $value): ?string
    {
        return match (Str::of((string) $value)->lower()->ascii()->replaceMatches('/[^a-z]/', '')->value()) {
            'certo', 'c', 'verdadeiro', 'v', 'true' => 'certo',
            'errado', 'e', 'falso', 'f', 'false' => 'errado',
            default => null,
        };
    }

    protected function multipleChoiceAnswer(?string $value, array $options): ?string
    {
        $answer = Str::of((string) $value)->lower()->ascii()->replaceMatches('/[^a-z]/', '')->value();

        return in_array($answer, collect($options)->pluck('label')->all(), true) ? $answer : null;
    }

    protected function statementKey(?string $statement): string
    {
        return Str::limit(QuestionTaxonomy::key(strip_tags((string) $statement)), 500, '');
    }

    protected function absoluteUrl(string $path): string
    {
        return Str::startsWith($path, ['http://', 'https://']) ? $path : url('/'.ltrim($path, '/'));
    }

    protected function value(array $data, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                return $data[$key];
            }
        }

        return null;
    }

    protected function stringValue(array $data, array $keys): ?string
    {
        $value = $this->value($data, $keys);

        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
