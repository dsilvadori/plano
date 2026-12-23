<?php

namespace App\Models;

use App\Services\Questions\QuestionIndexer;
use Database\Factories\QuestionBankFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class QuestionBank extends Model
{
    /** @use HasFactory<QuestionBankFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'course_id',
        'title',
        'exam_board',
        'exam_year',
        'exam_name',
        'source_type',
        'source_file_path',
        'status',
        'metadata',
    ];

    protected $casts = [
        'exam_year' => 'integer',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (QuestionBank $bank): void {
            $bank->course_id = null;
            // Banca em maiúsculas e sem espaços sobrando: "vunesp " e "VUNESP" são a mesma.
            $bank->exam_board = filled($bank->exam_board) ? mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $bank->exam_board))) : null;
            $bank->exam_name = filled($bank->exam_name) ? trim(preg_replace('/\s+/u', ' ', $bank->exam_name)) : null;
        });

        static::saved(function (QuestionBank $bank): void {
            // Banca, ano e concurso do caderno valem para as questões que não têm os próprios.
            if ($bank->wasChanged(['exam_board', 'exam_year', 'exam_name'])) {
                app(QuestionIndexer::class)->reindexAll($bank->id);
            }

            QuestionIndexer::forgetFacets();
        });

        // Excluir o caderno tira as questões do ar sem apagar o histórico dos alunos.
        static::deleted(function (QuestionBank $bank): void {
            if (! $bank->isForceDeleting()) {
                $bank->questions()->update(['deleted_at' => now()]);
            }

            QuestionIndexer::forgetFacets();
        });
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class)->orderBy('number')->orderBy('id');
    }

    public function modules(): BelongsToMany
    {
        return $this->belongsToMany(CourseModule::class, 'question_bank_course_module')
            ->withTimestamps()
            ->orderBy('course_modules.name');
    }

    public function tracks(): BelongsToMany
    {
        return $this->belongsToMany(CourseModuleTrack::class, 'question_bank_course_module_track')
            ->withTimestamps()
            ->orderBy('course_module_tracks.name');
    }

    public function lessons(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'question_bank_lesson')
            ->withTimestamps()
            ->orderBy('lessons.title');
    }

    public function importBatches(): HasMany
    {
        return $this->hasMany(QuestionImportBatch::class);
    }
}
