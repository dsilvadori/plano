<?php

namespace App\Models;

use App\Services\Questions\QuestionIndexer;
use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (Question $question): void {
            $question->course_id = null;
            $question->course_module_id = null;
            $question->lesson_id = null;
            $question->metadata = $question->normalizedMetadata();
            app(QuestionIndexer::class)->fill($question);
        });

        static::saved(function (Question $question): void {
            $question->syncCorrectOptionsFromAnswerKey();
            QuestionIndexer::forgetFacets();
        });

        // Excluir preserva o histórico dos alunos; o número fica livre para outra questão do caderno.
        static::deleted(function (Question $question): void {
            if (! $question->isForceDeleting()) {
                $question->newQueryWithoutScopes()->whereKey($question->getKey())->update(['number' => null]);
            }

            QuestionIndexer::forgetFacets();
        });
    }

    protected $fillable = [
        'question_bank_id',
        'course_id',
        'course_module_id',
        'lesson_id',
        'number',
        'subject',
        'topic',
        'subtopic',
        'statement',
        'type',
        'answer_key',
        'commentary',
        'commentary_provider',
        'source_reference',
        'difficulty',
        'status',
        'metadata',
        'exam_board',
        'exam_year',
        'exam_name',
        'institution',
        'position',
        'education_level',
        'formation_area',
        'practice_area',
        'origin',
        'is_annulled',
        'is_outdated',
        'support_text',
        'teacher_commentary',
    ];

    protected $casts = [
        'exam_year' => 'integer',
        'effective_year' => 'integer',
        'is_annulled' => 'boolean',
        'is_outdated' => 'boolean',
        'metadata' => 'array',
    ];

    public function bank(): BelongsTo
    {
        return $this->belongsTo(QuestionBank::class, 'question_bank_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(CourseModule::class, 'course_module_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('sort_order')->orderBy('label');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(QuestionAttempt::class);
    }

    public function states(): HasMany
    {
        return $this->hasMany(QuestionUserState::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(QuestionReport::class);
    }

    public function subjectTerm(): BelongsTo
    {
        return $this->belongsTo(QuestionTerm::class, 'subject_id');
    }

    public function topicTerm(): BelongsTo
    {
        return $this->belongsTo(QuestionTerm::class, 'topic_id');
    }

    public function boardTerm(): BelongsTo
    {
        return $this->belongsTo(QuestionTerm::class, 'board_id');
    }

    public function institutionTerm(): BelongsTo
    {
        return $this->belongsTo(QuestionTerm::class, 'institution_id');
    }

    public function examTerm(): BelongsTo
    {
        return $this->belongsTo(QuestionTerm::class, 'exam_id');
    }

    public function positionTerm(): BelongsTo
    {
        return $this->belongsTo(QuestionTerm::class, 'position_id');
    }

    /** Questões que o aluno pode resolver: publicadas, objetivas e de caderno publicado. */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('questions.status', 'published')
            ->whereIn('questions.type', ['multiple_choice', 'true_false'])
            // Lista pronta em vez de subconsulta: permite ao MySQL seguir o índice na ordem do id.
            ->whereIntegerInRaw('questions.question_bank_id', QuestionBank::query()->where('status', 'published')->pluck('id'));
    }

    /** Questões que podem entrar em simulado: com gabarito e não anuladas. */
    public function scopeGradable(Builder $query): void
    {
        $query->available()->whereNotNull('questions.answer_key')->where('questions.is_annulled', false);
    }

    public function hasHistory(): bool
    {
        return $this->attempts()->exists()
            || $this->states()->exists()
            || SimulationAttemptQuestion::query()->where('question_id', $this->id)->exists()
            || $this->getConnection()->table('simulation_question')->where('question_id', $this->id)->exists()
            || $this->getConnection()->table('question_notebook_items')->where('question_id', $this->id)->exists();
    }

    /**
     * Conteúdo guardado nas versões. Classificação (matéria, banca...) entra só para exibição da prova.
     *
     * @return array<string, mixed>
     */
    public function versionContent(): array
    {
        return [
            'statement' => $this->statement,
            'support_text' => $this->support_text,
            'type' => $this->type,
            'answer_key' => $this->answer_key,
            'correct_label' => $this->options->firstWhere('is_correct', true)?->normalizedLabel(),
            'commentary' => $this->commentary,
            'teacher_commentary' => $this->teacher_commentary,
            'images' => $this->imageUrls(),
            'image_description' => $this->imageDescription(),
            'image_position' => $this->imagePosition(),
            'options' => $this->options->map(fn (QuestionOption $option): array => [
                'label' => $option->normalizedLabel(),
                'text' => $option->text,
                'commentary' => $option->commentary,
            ])->values()->all(),
        ];
    }

    public function syncCorrectOptionsFromAnswerKey(): void
    {
        $answerKey = $this->correctOptionLabel();

        if ($answerKey === null) {
            $this->options()->update(['is_correct' => false]);

            return;
        }

        $this->options()->get()->each(function (QuestionOption $option) use ($answerKey): void {
            $isCorrect = $option->normalizedLabel() === $answerKey;

            if ((bool) $option->is_correct !== $isCorrect) {
                $option->forceFill(['is_correct' => $isCorrect])->saveQuietly();
            }
        });
    }

    /**
     * Atualiza as alternativas pela letra, sem apagar as que continuam (respostas dos alunos apontam para elas).
     *
     * @param  array<int, array{label: string, text: string, commentary?: ?string}>  $options
     */
    public function replaceOptions(array $options): void
    {
        $current = $this->options()->get()->keyBy('label');

        foreach (array_values($options) as $index => $option) {
            $model = $current->get($option['label']) ?? $this->options()->make(['label' => $option['label']]);
            $model->fill(['text' => $option['text'], 'sort_order' => $index + 1]);

            if (filled($option['commentary'] ?? null)) {
                $model->commentary = $option['commentary'];
            }

            $model->save();
        }

        $this->options()->whereNotIn('label', array_column($options, 'label'))->delete();
        $this->syncCorrectOptionsFromAnswerKey();
        $this->unsetRelation('options');
    }

    public function normalizedAnswerKey(): ?string
    {
        $answerKey = str($this->answer_key ?? '')->lower()->ascii()->squish()->value();

        return $answerKey !== '' ? $answerKey : null;
    }

    /**
     * Rótulo da alternativa correta. Em questões Certo/Errado o gabarito é
     * "certo"/"errado", mas as alternativas são rotuladas "c"/"e".
     */
    public function correctOptionLabel(): ?string
    {
        return match ($answerKey = $this->normalizedAnswerKey()) {
            'certo' => 'c',
            'errado' => 'e',
            default => $answerKey,
        };
    }

    public function imageUrls(): array
    {
        return collect(data_get($this->metadata, 'image_urls', []))
            ->filter()
            ->map(fn (mixed $path): ?string => is_string($path) ? $this->imageDisplayUrl($path) : null)
            ->filter()
            ->values()
            ->all();
    }

    public function imageDescription(): ?string
    {
        $description = trim((string) data_get($this->metadata, 'image_description', ''));

        return $description !== '' ? $description : null;
    }

    public function imagePosition(): string
    {
        $position = data_get($this->metadata, 'image_position', 'after_statement');

        return in_array($position, ['before_statement', 'after_statement'], true)
            ? $position
            : 'after_statement';
    }

    protected function imageDisplayUrl(string $path): string
    {
        if (str_starts_with($path, '/storage/')) {
            return '/media/public/'.substr($path, strlen('/storage/'));
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return $path;
        }

        return '/media/public/'.ltrim($path, '/');
    }

    protected function normalizedMetadata(): ?array
    {
        $metadata = $this->metadata;

        if (! is_array($metadata)) {
            return null;
        }

        $imageUrls = data_get($metadata, 'image_urls', []);

        if (is_string($imageUrls)) {
            $imageUrls = [$imageUrls];
        }

        if (is_array($imageUrls)) {
            data_set($metadata, 'image_urls', collect($imageUrls)
                ->map(function (mixed $value): ?string {
                    if (is_array($value)) {
                        $value = $value['path'] ?? $value['url'] ?? $value['file'] ?? null;
                    }

                    if (! is_string($value)) {
                        return null;
                    }

                    $value = trim($value);

                    if ($value === '' || str_starts_with($value, 'livewire-file:')) {
                        return null;
                    }

                    return $value;
                })
                ->filter()
                ->values()
                ->all());
        }

        $imagePosition = data_get($metadata, 'image_position');

        if (! in_array($imagePosition, ['before_statement', 'after_statement'], true)) {
            data_set($metadata, 'image_position', 'after_statement');
        }

        return $metadata;
    }
}
