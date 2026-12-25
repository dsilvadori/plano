<?php

namespace Tests\Feature;

use App\Filament\Resources\QuestionReports\Pages\EditQuestionReport;
use App\Filament\Resources\Questions\Pages\ListQuestions;
use App\Filament\Resources\Simulations\Pages\CreateSimulation;
use App\Filament\Resources\Simulations\Pages\EditSimulation;
use App\Filament\Resources\Simulations\RelationManagers\AttemptsRelationManager;
use App\Filament\Resources\Simulations\RelationManagers\QuestionsRelationManager;
use App\Models\Course;
use App\Models\CourseTrial;
use App\Models\Question;
use App\Models\QuestionAttempt;
use App\Models\QuestionBank;
use App\Models\QuestionNotebook;
use App\Models\QuestionReport;
use App\Models\QuestionUserState;
use App\Models\Simulation;
use App\Models\SimulationAttempt;
use App\Models\StudentCourse;
use App\Models\User;
use App\Services\Questions\QuestionFilters;
use App\Services\Questions\QuestionIndexer;
use App\Services\Questions\QuestionSearch;
use App\Services\Questions\SimulationBuilder;
use App\Services\Questions\SimulationRunner;
use App\Services\QuestionSpreadsheetImporter;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class CentralQuestionBankTest extends TestCase
{
    use RefreshDatabase;

    protected User $student;

    protected QuestionBank $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::factory()->create(['role' => 'student']);
        $this->bank = QuestionBank::query()->create([
            'title' => 'Caderno', 'status' => 'published', 'source_type' => 'xlsx',
            'exam_board' => 'vunesp', 'exam_year' => 2024, 'exam_name' => 'Prefeitura de Santos',
        ]);
    }

    protected function question(array $attributes = [], ?QuestionBank $bank = null): Question
    {
        static $sequence = 0;
        $sequence++;
        $question = Question::query()->create(array_merge([
            'question_bank_id' => ($bank ?? $this->bank)->id,
            'number' => $sequence,
            'subject' => 'Matemática',
            'topic' => 'Porcentagem',
            'statement' => "Enunciado {$sequence}",
            'type' => 'multiple_choice',
            'answer_key' => 'a',
            'commentary' => 'Comentário secreto',
            'status' => 'published',
        ], $attributes));
        $question->replaceOptions([['label' => 'a', 'text' => "Certa {$sequence}"], ['label' => 'b', 'text' => "Errada {$sequence}"]]);

        return $question->refresh();
    }

    protected function answer(Question $question, string $label = 'a'): void
    {
        $this->actingAs($this->student)->postJson(route('questions.answer', $question), [
            'question_option_id' => $question->options()->where('label', $label)->value('id'),
            'seconds' => 30,
        ])->assertOk();
    }

    /** @return array<int, int> */
    protected function ids(array $filters): array
    {
        return app(QuestionSearch::class)->query($this->student, QuestionFilters::from($filters))->orderBy('questions.id')->pluck('questions.id')->all();
    }

    protected function simulation(array $questions, array $attributes = []): Simulation
    {
        return app(SimulationBuilder::class)->createFromIds($attributes['user'] ?? $this->student, 'Prova', array_map(fn (Question $q) => $q->id, $questions), array_diff_key($attributes, ['user' => 1]) + ['shuffle' => false]);
    }

    protected function save(SimulationAttempt $attempt, array $answers)
    {
        $items = $attempt->items()->get();

        return $this->actingAs($this->student)->postJson(route('simulations.save', $attempt), [
            'items' => collect($answers)->map(fn (?string $answer, int $index) => ['id' => $items[$index]->id, 'answer' => $answer, 'marked' => false, 'seconds' => 20])->values()->all(),
        ]);
    }

    public function test_questions_are_classified_with_bank_defaults_own_values_and_reference(): void
    {
        $inherits = $this->question();
        $own = $this->question(['exam_board' => 'FGV', 'exam_year' => 2020, 'education_level' => 'Nível Superior', 'difficulty' => 'Difícil', 'institution' => 'TJSP']);
        $reference = $this->question(['source_reference' => 'VUNESP - Escrevente/TJ SP/2023']);

        $this->assertSame('VUNESP', $inherits->boardTerm->name);
        $this->assertSame(2024, $inherits->effective_year);
        $this->assertSame(['FGV', 2020, 'superior', 'dificil', 'TJSP'], [$own->boardTerm->name, $own->effective_year, $own->education_level, $own->difficulty, $own->institutionTerm->name]);
        $this->assertSame(['Escrevente', 'TJ SP'], [$reference->positionTerm->name, $reference->institutionTerm->name]);

        $this->bank->update(['exam_board' => 'Quadrix']);
        $this->assertSame('QUADRIX', $inherits->refresh()->boardTerm->name);
        $this->assertSame('FGV', $own->refresh()->boardTerm->name);
    }

    public function test_filters_combine_multiple_selections_and_default_exclusions(): void
    {
        $math = $this->question();
        $crase = $this->question(['subject' => 'Língua Portuguesa (Português)', 'topic' => 'Crase', 'statement' => 'Uso do acento grave em Atenção']);
        $law = $this->question(['subject' => 'Direito', 'topic' => 'Atos', 'origin' => 'authored']);
        $annulled = $this->question(['is_annulled' => true]);
        $outdated = $this->question(['is_outdated' => true]);
        $this->question(['status' => 'review']);

        $this->assertSame([$math->id, $crase->id, $law->id], $this->ids([]));
        $this->assertSame([$math->id, $crase->id, $law->id, $annulled->id, $outdated->id], $this->ids(['excluir' => ['']]));
        $this->assertSame([$math->id, $crase->id], $this->ids(['materia' => [$math->subject_id, $crase->subject_id]]));
        if (DB::getDriverName() === 'sqlite') {
            // O FULLTEXT do MySQL só enxerga linhas já confirmadas, e o teste roda dentro de uma transação.
            $this->assertSame([$crase->id], $this->ids(['q' => 'ATENCAO grave']));
        }

        $this->assertSame([$law->id], $this->ids(['q' => '#'.$law->id]));
        $this->assertSame([$math->id, $crase->id], $this->ids(['excluir' => ['ineditas', 'anuladas', 'desatualizadas']]));

        $facets = app(QuestionSearch::class)->facets();
        $this->assertSame((string) $crase->subject_id, collect($facets['assunto'])->firstWhere('label', 'Crase')['parent']);
    }

    public function test_student_situation_notebook_and_simulation_filters(): void
    {
        [$right, $wrong, $favorite, $free] = [$this->question(), $this->question(), $this->question(), $this->question()];
        $this->answer($right);
        $this->answer($wrong, 'b');
        $this->postJson(route('questions.state', $favorite), ['is_favorite' => true, 'note' => 'Rever fórmula'])->assertOk();
        $this->postJson(route('questions.state', $free), ['is_marked' => true])->assertOk();

        $this->assertSame([$right->id], $this->ids(['situacao' => 'acertei']));
        $this->assertSame([$wrong->id], $this->ids(['situacao' => 'errei']));
        $this->assertSame([$favorite->id, $free->id], $this->ids(['situacao' => 'nao-resolvidas']));
        $this->assertSame([$favorite->id], $this->ids(['situacao' => 'favoritas']));
        $this->assertSame([$free->id], $this->ids(['situacao' => 'revisar']));
        $this->assertSame([$favorite->id], $this->ids(['com' => ['anotacoes']]));

        $this->post(route('notebooks.store'), ['name' => 'Difíceis'])->assertRedirect();
        $notebook = QuestionNotebook::query()->firstOrFail();
        $this->postJson(route('notebooks.toggle', [$notebook, $right]), ['add' => true])->assertOk();
        $this->postJson(route('notebooks.toggle', [$notebook, $right]), ['add' => true])->assertOk();
        $this->assertSame(1, $notebook->questions()->count());
        $this->simulation([$wrong]);
        $this->assertSame([$favorite->id, $free->id], $this->ids(['excluir' => ['cadernos', 'simulados']]));

        // A última resposta define a situação, e o histórico guarda todas.
        $this->answer($wrong);
        $this->assertSame([], $this->ids(['situacao' => 'errei']));
        $this->assertSame(2, $wrong->attempts()->count());
        $this->assertSame(30, $wrong->attempts()->first()->seconds);
    }

    public function test_training_pages_render_and_navigation_survives_answering(): void
    {
        [$first, $second, $third] = [$this->question(), $this->question(), $this->question()];
        $query = ['situacao' => 'nao-resolvidas'];

        $this->actingAs($this->student)->get(route('questions.index', $query))->assertOk()
            ->assertSee('Treinamento de questões')->assertSee('Marcadas para revisão')->assertSee('Simulados dos Professores');
        $this->getJson(route('questions.count', $query))->assertExactJson(['count' => 3]);
        $this->answer($second);
        // Mesmo fora da lista depois de respondida, a questão continua apontando para as vizinhas.
        $this->get(route('questions.solve', [$second->id] + $query))->assertOk()
            ->assertSee(e(route('questions.solve', [$first->id] + $query)), false)
            ->assertSee(e(route('questions.solve', [$third->id] + $query)), false)
            ->assertDontSee('Comentário secreto');

        $this->post(route('questions.filters.store'), ['name' => 'Novas', 'situacao' => 'nao-resolvidas'])->assertRedirect();
        $this->get(route('questions.index'))->assertSee('Novas');
        $this->postJson(route('questions.report', $first), ['reason' => 'gabarito', 'message' => 'É a B'])->assertOk();
        $this->assertDatabaseHas('question_reports', ['question_id' => $first->id, 'status' => 'open']);
    }

    public function test_quick_simulation_reports_shortage_and_never_repeats_questions(): void
    {
        $first = $this->question(['statement' => 'Quanto é 10%?']);
        $copy = $this->question(['statement' => 'Quanto é 10%?']);
        $copy->replaceOptions($first->options->map->only(['label', 'text'])->all());
        $this->question();
        $payload = ['title' => 'Rápido', 'mode' => 'quick', 'quantity' => 3, 'timed' => 0, 'random' => 1, 'filters' => ['materia' => [$first->subject_id]]];

        $this->actingAs($this->student)->from(route('simulations.create'))->post(route('simulations.store'), $payload)
            ->assertRedirect(route('simulations.create'))->assertSessionHasErrors('availability')->assertSessionHas('available_total', 2);
        $this->assertSame(0, Simulation::query()->count());
        $this->get(route('simulations.create'))->assertOk()->assertSee('com as 2 questões');

        $this->post(route('simulations.store'), $payload + ['accept_partial' => 1])->assertSessionHasNoErrors();
        $this->assertSame(2, Simulation::query()->firstOrFail()->questions()->count());
    }

    public function test_simulation_by_subject_respects_quantities_topics_and_pool(): void
    {
        $solved = $this->question();
        $this->question();
        $this->question(['topic' => 'Juros']);
        $portuguese = $this->question(['subject' => 'Português', 'topic' => 'Crase']);
        $this->answer($solved);

        $this->post(route('simulations.store'), [
            'title' => 'Por matéria', 'mode' => 'subjects', 'timed' => 1, 'duration_minutes' => 60, 'pool' => 'nao-resolvidas', 'random' => 1,
            'blocks' => [
                ['materia' => $solved->subject_id, 'quantity' => 1, 'assunto' => [$solved->topic_id]],
                ['materia' => $portuguese->subject_id, 'quantity' => 1],
            ],
        ])->assertSessionHasNoErrors();

        $simulation = Simulation::query()->firstOrFail();
        $this->assertSame([$solved->id + 1, $portuguese->id], $simulation->questions()->pluck('questions.id')->all());
        $this->assertSame(60, $simulation->duration_minutes);
        $this->get(route('simulations.show', $simulation))->assertOk();
        $this->get(route('simulations.create', ['semelhante' => $simulation->id]))->assertOk();
    }

    public function test_exam_flow_hides_answers_autosaves_and_feeds_history(): void
    {
        $questions = [$this->question(), $this->question(), $this->question()];
        $simulation = $this->simulation($questions, ['duration_minutes' => 30]);

        $this->actingAs($this->student)->post(route('simulations.start', $simulation))->assertRedirect();
        $attempt = SimulationAttempt::query()->firstOrFail();
        $this->post(route('simulations.start', $simulation));
        $this->assertSame(1, SimulationAttempt::query()->count());

        $this->get(route('simulations.run', $attempt))->assertOk()->assertSee('Certa')->assertDontSee('Comentário secreto')->assertDontSee('Gabarito');
        $this->save($attempt, ['a', 'b', null])->assertOk()->assertJson(['finished' => false]);
        $this->assertSame(0, QuestionAttempt::query()->count());

        // Mudar o gabarito durante ou depois da prova não altera o resultado.
        $questions[0]->update(['answer_key' => 'b', 'statement' => 'Texto novo']);
        $this->post(route('simulations.finish', $attempt))->assertRedirect(route('simulations.result', $attempt));
        $this->post(route('simulations.finish', $attempt));

        $attempt->refresh();
        $this->assertSame([1, 1, 1, 33], [$attempt->correct, $attempt->wrong, $attempt->blank, $attempt->percentage()]);
        $this->assertSame(2, QuestionAttempt::query()->where('source', 'simulation')->count());
        $this->assertSame([$questions[1]->id], $this->ids(['situacao' => 'errei']));
        $this->get(route('simulations.result', $attempt))->assertOk()->assertSee('Comentário secreto')->assertDontSee('Texto novo');
        $this->get(route('simulations.result', [$attempt, 'ver' => 'brancos']))->assertOk();
        $this->get(route('performance.index'))->assertOk()->assertSee('Matemática');
        $this->get(route('performance.index', ['origem' => 'training']))->assertOk()->assertSee('Nenhuma resposta neste período');

        $this->post(route('simulations.notebook', $attempt), ['name' => 'Errei'])->assertSessionHasNoErrors();
        $this->assertSame([$questions[1]->id], QuestionNotebook::query()->firstOrFail()->questions()->pluck('questions.id')->all());
        $this->post(route('simulations.derive', $attempt), ['only' => 'wrong'])->assertRedirect();
        $this->assertSame(1, Simulation::query()->latest('id')->first()->questions()->count());

        $this->post(route('simulations.start', $simulation));
        $this->assertSame([1, 2], $simulation->attempts()->orderBy('number')->pluck('number')->all());
        $this->assertSame(1, $attempt->refresh()->correct);
        $this->get(route('simulations.index'))->assertOk()->assertSee('Em andamento');
    }

    public function test_time_rules_with_and_without_pause(): void
    {
        $this->freezeTime();
        $runner = app(SimulationRunner::class);
        $strict = $runner->start($this->simulation([$this->question()], ['duration_minutes' => 10, 'can_pause' => false]), $this->student);
        $paused = $runner->start($this->simulation([$this->question()], ['duration_minutes' => 10, 'can_pause' => true]), $this->student);

        $this->travel(60)->seconds();
        $this->save($strict, ['a']);
        $runner->pause($strict);
        $runner->pause($paused);
        $this->travel(2)->hours();
        $this->assertSame(540, $paused->refresh()->remainingSeconds());

        // Tempo esgotado: a resposta atrasada não entra e a prova é corrigida com o que foi salvo.
        $this->save($strict, ['b'])->assertJson(['finished' => true]);
        $strict->refresh();
        $this->assertSame([true, 1, 600], [$strict->isFinished(), $strict->correct, $strict->elapsed_seconds]);

        // Página fechada sem pausar: conta só até o último sinal.
        $runner->touch($paused);
        $this->travel(5)->hours();
        $this->assertSame(540, $paused->remainingSeconds());
    }

    public function test_students_cannot_access_each_others_data(): void
    {
        $question = $this->question();
        $simulation = $this->simulation([$question]);
        $attempt = app(SimulationRunner::class)->start($simulation, $this->student);
        $notebook = QuestionNotebook::query()->create(['user_id' => $this->student->id, 'name' => 'Meu']);
        $this->actingAs(User::factory()->create(['role' => 'student']));

        $this->get(route('simulations.show', $simulation))->assertNotFound();
        $this->post(route('simulations.start', $simulation))->assertNotFound();
        $this->delete(route('simulations.destroy', $simulation))->assertNotFound();
        $this->get(route('simulations.run', $attempt))->assertNotFound();
        $this->get(route('simulations.result', $attempt))->assertNotFound();
        $this->get(route('notebooks.show', $notebook))->assertNotFound();
        $this->postJson(route('notebooks.toggle', [$notebook, $question]), ['add' => true])->assertNotFound();
    }

    public function test_teacher_simulation_respects_courses_dates_and_answer_release(): void
    {
        $course = Course::factory()->create(['is_active' => true]);
        $question = $this->question();
        $simulation = $this->simulation([$question], ['kind' => 'teacher', 'user' => User::factory()->create(['role' => 'teacher']), 'answers_release_at' => now()->addDay()]);
        $simulation->courses()->attach($course);

        $this->actingAs($this->student)->get(route('simulations.teachers'))->assertOk()->assertDontSee('>Prova<', false);
        $this->get(route('simulations.show', $simulation))->assertNotFound();

        StudentCourse::query()->create(['user_id' => $this->student->id, 'course_id' => $course->id, 'source' => 'manual']);
        $this->get(route('simulations.teachers'))->assertSee('>Prova<', false);
        $this->post(route('simulations.start', $simulation));
        $attempt = SimulationAttempt::query()->firstOrFail();
        $this->save($attempt, ['b']);
        $this->post(route('simulations.finish', $attempt));

        // Antes da liberação nada revela o resultado.
        $this->get(route('simulations.result', $attempt))->assertOk()->assertSee('serão liberados')->assertDontSee('Comentário secreto')->assertDontSee('Aproveitamento');
        $this->get(route('simulations.show', $simulation))->assertSee('Aguardando gabarito');
        $this->post(route('simulations.derive', $attempt), ['only' => 'wrong'])->assertForbidden();
        $this->assertSame([], $this->ids(['situacao' => 'errei']));

        $this->travel(2)->days();
        $this->artisan('simulations:maintain');
        $this->assertSame([$question->id], $this->ids(['situacao' => 'errei']));
        $this->get(route('simulations.result', $attempt))->assertSee('Comentário secreto');
        $this->delete(route('simulations.destroy', $simulation))->assertForbidden();
    }

    public function test_trial_limit_applies_to_simulations(): void
    {
        config(['trial.questions_per_day' => 2]);
        $course = Course::factory()->create(['is_active' => true]);
        CourseTrial::query()->create(['user_id' => $this->student->id, 'course_id' => $course->id, 'cpf' => '52998224725', 'started_at' => now(), 'expires_at' => now()->addDays(7)]);
        $big = $this->simulation([$this->question(), $this->question(), $this->question()]);
        $small = $this->simulation([$this->question(), $this->question()]);

        $this->actingAs($this->student)->post(route('simulations.start', $big))->assertSessionHasErrors('simulation');
        $this->post(route('simulations.start', $small))->assertSessionHasNoErrors();
        $this->assertSame(1, SimulationAttempt::query()->count());
    }

    public function test_reimport_and_deletion_preserve_student_history(): void
    {
        $kept = $this->question(['number' => 901, 'statement' => 'Qual é a capital do Brasil hoje?']);
        $gone = $this->question(['number' => 902, 'statement' => 'Questão que saiu da planilha']);
        $unused = $this->question(['number' => 903, 'statement' => 'Nunca respondida']);
        $this->answer($kept);
        $this->answer($gone, 'b');

        $csv = tempnam(sys_get_temp_dir(), 'q').'.csv';
        file_put_contents($csv, mb_convert_encoding("numero;materia;assunto;enunciado;alternativa_a;alternativa_b;gabarito;escolaridade;orgao;comentario_a\n"
            ."901;Geografia;Capitais;\"Qual é a capital do Brasil, hoje?\";Brasília;Rio;A;Médio;IBGE;Desde 1960\n902;Geografia;Capitais;Pergunta totalmente diferente;X;Y;B;;;\n", 'Windows-1252', 'UTF-8'));
        app(QuestionSpreadsheetImporter::class)->import($this->bank->fresh(), $csv);
        unlink($csv);

        $kept->refresh();
        $this->assertSame(['Geografia', 'medio', 'IBGE', 'Comentário secreto'], [$kept->subject, $kept->education_level, $kept->institution, $kept->commentary]);
        $this->assertSame('Desde 1960', $kept->options()->first()->commentary);
        $this->assertSoftDeleted($gone);
        $this->assertDatabaseMissing('questions', ['id' => $unused->id]);
        $this->assertSame(2, QuestionAttempt::query()->count());
        $this->assertSame(2, $this->bank->questions()->count());

        $this->bank->fresh()->delete();
        $this->assertSame([], $this->ids([]));
        $this->assertSame(2, QuestionAttempt::query()->count());
    }

    public function test_user_states_can_be_rebuilt_from_history(): void
    {
        $question = $this->question();
        $this->answer($question, 'b');
        $this->answer($question);
        QuestionUserState::query()->update(['attempts_count' => 0, 'last_is_correct' => null, 'is_favorite' => true]);

        app(QuestionIndexer::class)->rebuildUserStates();

        $state = QuestionUserState::query()->firstOrFail();
        $this->assertSame([2, 1, true, true], [$state->attempts_count, $state->wrong_count, $state->last_is_correct, $state->is_favorite]);
    }

    public function test_weak_points_simulation_uses_topics_the_student_misses(): void
    {
        $weak = collect(range(1, 6))->map(fn () => $this->question(['topic' => 'Juros']));
        $strong = collect(range(1, 5))->map(fn () => $this->question(['topic' => 'MMC']));
        $weak->take(5)->each(fn (Question $question) => $this->answer($question, 'b'));
        $strong->each(fn (Question $question) => $this->answer($question));

        $this->get(route('performance.index'))->assertOk()->assertSee('Rever erradas');
        $this->post(route('simulations.weak-points'))->assertSessionHasNoErrors();
        $topics = Simulation::query()->firstOrFail()->questions()->pluck('topic')->unique()->values()->all();
        $this->assertSame(['Juros'], $topics);
    }

    public function test_admin_manages_simulations_reports_bulk_edit_and_duplicates(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        [$one, $two, $three] = [$this->question(['statement' => 'Igual']), $this->question(['statement' => 'Igual']), $this->question()];

        Livewire::test(ListQuestions::class)->filterTable('duplicates')->assertCanSeeTableRecords([$one, $two])->assertCanNotSeeTableRecords([$three])
            ->callTableBulkAction('bulkEdit', [$one, $two], ['topic' => 'Juros', 'is_annulled' => 0, 'position' => 'Escriturário']);
        $this->assertSame(['Juros', 'Escriturário', 'Matemática'], [$one->refresh()->topicTerm->name, $one->positionTerm->name, $one->subject]);

        Livewire::test(CreateSimulation::class)->fillForm(['title' => 'Oficial', 'status' => 'published'])->call('create')->assertHasNoFormErrors();
        $simulation = Simulation::query()->firstOrFail();
        $this->assertSame(['teacher', $admin->id], [$simulation->kind, $simulation->user_id]);
        $manager = ['ownerRecord' => $simulation, 'pageClass' => EditSimulation::class];
        $undoRepeaterFake = Repeater::fake();
        Livewire::test(QuestionsRelationManager::class, $manager)
            ->callTableAction('add', data: ['questions' => [$three->id]])
            ->callTableAction('draw', data: ['blocks' => [['materia' => $one->subject_id, 'quantity' => 5]]])->assertHasNoTableActionErrors();
        $undoRepeaterFake();
        $this->assertEqualsCanonicalizing([$one->id, $two->id, $three->id], $simulation->questions()->pluck('questions.id')->all());

        app(SimulationRunner::class)->finish(app(SimulationRunner::class)->start($simulation, $this->student));
        Livewire::test(AttemptsRelationManager::class, $manager)->assertCanSeeTableRecords(SimulationAttempt::all());
        $this->get('/admin/simulados/'.$simulation->id.'/edit')->assertOk();
        $this->get('/admin/questions/'.$one->id.'/edit')->assertOk();

        $report = QuestionReport::query()->create(['user_id' => $this->student->id, 'question_id' => $one->id, 'reason' => 'gabarito']);
        $this->get('/admin/question-reports')->assertOk();
        Livewire::test(EditQuestionReport::class, ['record' => $report->id])->fillForm(['status' => 'resolved'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($admin->id, $report->refresh()->resolved_by);
    }

    public function test_teacher_only_reaches_own_simulations_panel(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $mine = $this->simulation([$this->question()], ['kind' => 'teacher', 'user' => $teacher]);
        $other = $this->simulation([$this->question()], ['kind' => 'teacher', 'user' => User::factory()->create(['role' => 'teacher'])]);

        $this->actingAs($teacher)->get('/')->assertRedirect('/professor');
        $this->get('/professor/simulados')->assertOk();
        $this->get("/professor/simulados/{$mine->id}/edit")->assertOk();
        $this->get("/professor/simulados/{$other->id}/edit")->assertNotFound();
        $this->get('/admin')->assertForbidden();
        $this->get('/admin/questions')->assertForbidden();
        $this->get(route('questions.index'))->assertForbidden();
        $this->actingAs($this->student)->get('/professor/simulados')->assertForbidden();
    }

    public function test_question_excerpt_hides_markup_and_keeps_fill_in_blanks(): void
    {
        $this->assertSame(
            'Assinale a correta e preencha: ______ texto ______.',
            \App\Support\QuestionTextRenderer::toExcerpt('Assinale a **correta** e ==preencha==: ______ texto ______.'),
        );
    }

    public function test_exam_is_read_from_the_reference_formats_already_in_use(): void
    {
        $this->bank->update(['exam_board' => null, 'exam_year' => null]);

        foreach ([
            'PDF p. 16; VUNESP - ARH (Pref Itatiba)/Pref Itatiba/2025 Língua Portuguesa (Português) - Aposto' => ['VUNESP', 'ARH', 'Pref Itatiba', 2025],
            'Página 11 do PDF; VUNESP - Cont (Pref Taubaté)/Pref Taubaté/2024; questão 38.' => ['VUNESP', 'Cont', 'Pref Taubaté', 2024],
            'VUNESP - Ag (Pref Itapevi)/Pref Itapevi/Matemática/2023' => ['VUNESP', 'Ag', 'Pref Itapevi', 2023],
            'Página 16 do PDF - VUNESP - Prof (Pref GRU)/Pref GRU/2021' => ['VUNESP', 'Prof', 'Pref GRU', 2021],
            'PDF p. 21; VUNESP - Prof (Pref X)/Pref X/Ensino | Fundamental/Educação Física/2024; Língua Portuguesa' => ['VUNESP', 'Prof', 'Pref X', 2024],
            'PDF p. 4/13 – VUNESP - Ag (CM Marília)/CM Marília/Segurança Legislativa/2025' => ['VUNESP', 'Ag', 'CM Marília', 2025],
            'PDF p. 20-21; VUNESP - Esc (TJ SP)/2007; gabarito no PDF p. 22.' => ['VUNESP', 'Esc', 'TJ SP', 2007],
            'Página 7 do PDF. IBAM - Ag (CM Itapeva (SP))/CM Itapeva (SP)/2025.' => ['IBAM', 'Ag', 'CM Itapeva (SP)', 2025],
            'VUNESP - AuxP MPE SP/MPE SP/2019' => ['VUNESP', 'AuxP', 'MPE SP', 2019],
            'QUADRIX | CAU-RN | Assistente Administrativo | 2024 | Q2520083 | p. 2' => ['QUADRIX', 'Assistente Administrativo', 'CAU-RN', 2024],
            'QUADRIX | CRESS-PR | 2018 | Assistente Administrativo | item 77 | PDF p. 5' => ['QUADRIX', 'Assistente Administrativo', 'CRESS-PR', 2018],
            'PDF p. 2 e p. 6 - Questão 1 - Lei nº 8.142/1990 - SUS' => [null, null, null, null],
            'VC | TJSP Escrevente | Estilo VUNESP | Q01 | PDF p. 2; gab. 10' => [null, null, null, null],
        ] as $reference => $expected) {
            $question = $this->question(['source_reference' => $reference])->refresh();

            $this->assertSame($expected, [$question->boardTerm?->name, $question->positionTerm?->name, $question->institutionTerm?->name, $question->effective_year], $reference);
        }
    }
}
