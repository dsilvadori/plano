<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Banco de questões centralizado: só acrescenta tabelas e colunas. Nenhuma questão,
 * resposta ou vínculo existente é alterado aqui (o preenchimento fica na migração seguinte).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Matérias, assuntos, subassuntos, bancas, concursos, órgãos, cargos e áreas.
        // parent_id = 0 quando não há pai (NULL não garantiria a unicidade).
        Schema::create('question_terms', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->unsignedBigInteger('parent_id')->default(0);
            $table->string('name');
            $table->string('key', 191);
            $table->timestamps();

            $table->unique(['kind', 'parent_id', 'key']);
        });

        Schema::table('question_banks', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('questions', function (Blueprint $table) {
            // Dados da prova por questão; em branco, valem os do caderno.
            $table->string('exam_board')->nullable();
            $table->unsignedSmallInteger('exam_year')->nullable();
            $table->string('exam_name')->nullable();
            $table->string('institution')->nullable();
            $table->string('position')->nullable();
            $table->string('education_level', 20)->nullable()->index();
            $table->string('formation_area')->nullable();
            $table->string('practice_area')->nullable();
            $table->string('origin', 20)->nullable()->index();
            $table->boolean('is_annulled')->default(false);
            $table->boolean('is_outdated')->default(false);
            $table->longText('support_text')->nullable();
            $table->longText('teacher_commentary')->nullable();

            // Colunas calculadas pelo QuestionIndexer, usadas nos filtros.
            foreach (['subject', 'topic', 'subtopic', 'board', 'institution', 'exam', 'position', 'formation', 'practice'] as $term) {
                $table->unsignedBigInteger($term.'_id')->nullable()->index();
            }

            $table->unsignedSmallInteger('effective_year')->nullable()->index();
            $table->string('content_hash', 40)->nullable()->index();
            $table->longText('search_text')->nullable();
            $table->softDeletes();

            // O primeiro atende à listagem em ordem de id; o segundo, às contagens sem ler a tabela.
            $table->index(['status', 'deleted_at', 'is_annulled', 'is_outdated'], 'questions_listing_index');
            $table->index(['status', 'deleted_at', 'is_annulled', 'is_outdated', 'type', 'question_bank_id', 'subject_id'], 'questions_counting_index');
            // Coberto pelos dois acima; sozinho, atrai o otimizador para um plano bem mais lento.
            $table->dropIndex(['status']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('questions', fn (Blueprint $table) => $table->fullText('search_text'));
        }

        Schema::table('question_options', function (Blueprint $table) {
            $table->longText('commentary')->nullable();
        });

        // Conteúdo da questão no momento em que foi respondida; mudar o gabarito depois não altera resultados.
        Schema::create('question_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->string('hash', 40);
            $table->json('content');
            $table->timestamps();

            $table->unique(['question_id', 'hash']);
        });

        Schema::create('question_user_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('attempts_count')->default(0);
            $table->unsignedInteger('wrong_count')->default(0);
            $table->boolean('last_is_correct')->nullable();
            $table->timestamp('last_answered_at')->nullable();
            $table->boolean('is_favorite')->default(false);
            $table->boolean('is_marked')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'question_id']);
        });

        Schema::create('simulations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10)->default('student')->index();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('target_exam')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->boolean('can_pause')->default(true);
            $table->boolean('shuffle')->default(true);
            $table->date('scheduled_for')->nullable();
            $table->json('config')->nullable();
            $table->string('status', 10)->default('published')->index();
            $table->timestamp('available_from')->nullable();
            $table->timestamp('available_until')->nullable();
            $table->timestamp('answers_release_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('simulation_question', function (Blueprint $table) {
            $table->id();
            $table->foreignId('simulation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);

            $table->unique(['simulation_id', 'question_id']);
        });

        Schema::create('course_simulation', function (Blueprint $table) {
            $table->foreignId('simulation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->primary(['simulation_id', 'course_id']);
        });

        Schema::create('simulation_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('simulation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number')->default(1);
            $table->string('status', 12)->default('in_progress')->index();
            // Regras copiadas do simulado no início: mudar o simulado depois não afeta a prova em curso.
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->boolean('can_pause')->default(true);
            $table->timestamp('started_at');
            $table->unsignedInteger('elapsed_seconds')->default(0);
            $table->timestamp('resumed_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedSmallInteger('total')->default(0);
            $table->unsignedSmallInteger('correct')->default(0);
            $table->unsignedSmallInteger('wrong')->default(0);
            $table->unsignedSmallInteger('blank')->default(0);
            // Quando as respostas entraram no histórico (depois da liberação do gabarito).
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();

            $table->unique(['simulation_id', 'user_id', 'number']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('simulation_attempt_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('simulation_attempt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_version_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('answer_label', 5)->nullable();
            $table->boolean('is_correct')->nullable();
            $table->boolean('is_marked')->default(false);
            $table->unsignedInteger('seconds')->default(0);
            $table->timestamp('answered_at')->nullable();

            $table->unique(['simulation_attempt_id', 'question_id'], 'sim_attempt_question_unique');
        });

        Schema::table('question_attempts', function (Blueprint $table) {
            $table->string('source', 12)->default('training');
            $table->foreignId('simulation_attempt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('question_version_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('seconds')->nullable();

            $table->index(['user_id', 'answered_at']);
        });

        Schema::create('question_notebooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('question_notebook_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_notebook_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['question_notebook_id', 'question_id'], 'notebook_question_unique');
        });

        Schema::create('question_saved_filters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->json('filters');
            $table->timestamps();
        });

        Schema::create('question_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 30);
            $table->text('message')->nullable();
            $table->string('status', 12)->default('open')->index();
            $table->text('admin_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('question_attempts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('simulation_attempt_id');
            $table->dropConstrainedForeignId('question_version_id');
        });
        // A FK de user_id precisa de um índice próprio antes de remover o composto (já existe em um segundo rollback).
        if (! Schema::hasIndex('question_attempts', ['user_id'])) {
            Schema::table('question_attempts', fn (Blueprint $table) => $table->index('user_id', 'question_attempts_user_id_foreign'));
        }
        Schema::table('question_attempts', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'answered_at']);
            $table->dropColumn(['source', 'seconds']);
        });

        foreach ([
            'question_reports', 'question_saved_filters', 'question_notebook_items', 'question_notebooks',
            'simulation_attempt_questions', 'simulation_attempts', 'course_simulation', 'simulation_question',
            'simulations', 'question_user_states', 'question_versions',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('question_options', fn (Blueprint $table) => $table->dropColumn('commentary'));

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('questions', fn (Blueprint $table) => $table->dropFullText(['search_text']));
        }

        $indexed = [
            'education_level', 'origin', 'effective_year', 'content_hash',
            'subject_id', 'topic_id', 'subtopic_id', 'board_id', 'institution_id', 'exam_id', 'position_id', 'formation_id', 'practice_id',
        ];

        Schema::table('questions', function (Blueprint $table) use ($indexed) {
            foreach ($indexed as $column) {
                $table->dropIndex([$column]);
            }

            $table->index('status');
            $table->dropIndex('questions_listing_index');
            $table->dropIndex('questions_counting_index');
        });
        Schema::table('questions', fn (Blueprint $table) => $table->dropColumn([
            ...$indexed, 'is_annulled', 'is_outdated', 'exam_board', 'exam_year', 'exam_name', 'institution', 'position', 'formation_area', 'practice_area',
            'support_text', 'teacher_commentary', 'search_text', 'deleted_at',
        ]));
        Schema::table('question_banks', fn (Blueprint $table) => $table->dropSoftDeletes());
        Schema::dropIfExists('question_terms');
    }
};
