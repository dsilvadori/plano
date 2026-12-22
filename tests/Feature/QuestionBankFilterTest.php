<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Question;
use App\Models\QuestionAttempt;
use App\Models\QuestionBank;
use App\Models\User;
use App\Support\QuestionTaxonomy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuestionBankFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function bank(string $title, array $questions, array $attributes = []): QuestionBank
    {
        $bank = QuestionBank::query()->create(array_merge([
            'title' => $title,
            'status' => 'published',
            'source_type' => 'xlsx',
        ], $attributes));

        foreach ($questions as $index => [$subject, $topic]) {
            $question = Question::query()->create([
                'question_bank_id' => $bank->id,
                'number' => $index + 1,
                'subject' => $subject,
                'topic' => $topic,
                'statement' => "Enunciado {$title} {$index}",
                'type' => 'multiple_choice',
                'answer_key' => 'a',
                'status' => 'published',
            ]);
            $question->options()->create(['label' => 'a', 'text' => 'Certa', 'sort_order' => 1]);
            $question->options()->create(['label' => 'b', 'text' => 'Errada', 'sort_order' => 2]);
            $question->syncCorrectOptionsFromAnswerKey();
        }

        return $bank;
    }

    protected function answer(User $user, Question $question, bool $correct): void
    {
        $option = $question->options()->where('is_correct', $correct)->first();

        QuestionAttempt::query()->create([
            'user_id' => $user->id,
            'question_id' => $question->id,
            'question_option_id' => $option->id,
            'answer_label' => $option->label,
            'is_correct' => $correct,
            'answered_at' => now(),
        ]);
    }

    public function test_taxonomy_normalizes_imported_variations(): void
    {
        $this->assertSame('Língua Portuguesa', QuestionTaxonomy::subject('Língua Portuguesa (Português)'));
        $this->assertSame('Operações com Frações', QuestionTaxonomy::topic('Operações com Frações – Parte V'));
        $this->assertSame('Mozilla Firefox', QuestionTaxonomy::topic('Mozilla Firefox - Aula 06'));
        $this->assertSame('Procedimentos Internet', QuestionTaxonomy::topic('Procedimentos Internet III'));
        $this->assertSame('Windows 10', QuestionTaxonomy::topic('Windows 10'));
        $this->assertSame('Microsoft Edge', QuestionTaxonomy::topic('Microsoft Edge 02'));
        $this->assertSame(QuestionTaxonomy::key('Classes de Palavras'), QuestionTaxonomy::key('Classes de palavras'));
    }

    public function test_index_filters_by_subject_merging_variants_and_by_topic(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->bank('Crase e regência', [['Língua Portuguesa', 'Crase']]);
        $this->bank('Substantivos', [['Língua Portuguesa (Português)', 'Classes de Palavras']]);
        $this->bank('Frações I', [['Matemática', 'Operações com Frações - Parte IV']]);

        $this->actingAs($admin)
            ->get(route('questions.index'))
            ->assertOk()
            ->assertSee('Língua Portuguesa <span class="opacity-70">(2)</span>', false)
            ->assertSee('Crase e regência')
            ->assertSee('Frações I');

        $this->actingAs($admin)
            ->get(route('questions.index', ['materia' => 'Língua Portuguesa']))
            ->assertOk()
            ->assertSee('Crase e regência')
            ->assertSee('Substantivos')
            ->assertDontSee('Frações I');

        $this->actingAs($admin)
            ->get(route('questions.index', ['assunto' => 'Operações com Frações']))
            ->assertOk()
            ->assertSee('Frações I')
            ->assertDontSee('Crase e regência');
    }

    public function test_index_search_matches_topics_and_exam_metadata(): void
    {
        config(['questions.show_exam_board' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->bank('Caderno A', [['Informática', 'Windows 10']], ['exam_board' => 'vunesp', 'exam_name' => 'Gabaritando Contagem']);
        $this->bank('Caderno B', [['Matemática', 'Porcentagem']], ['exam_board' => 'fgv']);

        $this->actingAs($admin)
            ->get(route('questions.index', ['q' => 'windows']))
            ->assertSee('Caderno A')
            ->assertDontSee('Caderno B');

        $this->actingAs($admin)
            ->get(route('questions.index', ['banca' => 'FGV']))
            ->assertSee('Caderno B')
            ->assertDontSee('Caderno A');

        $this->actingAs($admin)
            ->get(route('questions.index', ['concurso' => 'Gabaritando Contagem']))
            ->assertSee('Caderno A')
            ->assertDontSee('Caderno B');
    }

    public function test_index_filters_by_student_progress(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $untouched = $this->bank('Nunca aberto', [['Matemática', 'Porcentagem']]);
        $partial = $this->bank('Metade feita', [['Matemática', 'Juros'], ['Matemática', 'Juros']]);
        $done = $this->bank('Tudo feito', [['Matemática', 'MMC']]);

        $this->answer($admin, $partial->questions()->first(), false);
        $this->answer($admin, $done->questions()->first(), true);

        $this->actingAs($admin)->get(route('questions.index', ['situacao' => 'nao-iniciados']))
            ->assertSee('Nunca aberto')->assertDontSee('Metade feita')->assertDontSee('Tudo feito');

        $this->actingAs($admin)->get(route('questions.index', ['situacao' => 'em-andamento']))
            ->assertSee('Metade feita')->assertDontSee('Nunca aberto')->assertDontSee('Tudo feito');

        $this->actingAs($admin)->get(route('questions.index', ['situacao' => 'concluidos']))
            ->assertSee('Tudo feito')->assertDontSee('Metade feita');

        $this->actingAs($admin)->get(route('questions.index', ['situacao' => 'com-erros']))
            ->assertSee('Metade feita')
            ->assertSee('Revisar 1 erro(s)')
            ->assertDontSee('Tudo feito');

        $this->assertNotNull($untouched);
    }

    public function test_course_filter_only_lists_banks_linked_to_that_course(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $courseA = Course::factory()->create(['name' => 'Curso Alfa']);
        $courseB = Course::factory()->create(['name' => 'Curso Beta']);
        $student->courses()->attach([$courseA->id => ['source' => 'manual'], $courseB->id => ['source' => 'manual']]);
        $moduleA = CourseModule::factory()->create(['course_id' => $courseA->id]);
        $moduleB = CourseModule::factory()->create(['course_id' => $courseB->id]);

        $this->bank('Caderno do Alfa', [['Matemática', 'Porcentagem']])->modules()->attach($moduleA);
        $this->bank('Caderno do Beta', [['Matemática', 'Porcentagem']])->modules()->attach($moduleB);

        $this->actingAs($student)
            ->get(route('questions.index', ['curso' => $courseA->id]))
            ->assertOk()
            ->assertSee('Caderno do Alfa')
            ->assertDontSee('Caderno do Beta');
    }

    public function test_every_published_bank_is_available_to_students_regardless_of_course(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $otherCourse = Course::factory()->create(['name' => 'Curso de outra pessoa']);
        $module = CourseModule::factory()->create(['course_id' => $otherCourse->id]);
        $bank = $this->bank('Caderno de outro curso', [['Matemática', 'Porcentagem']]);
        $bank->modules()->attach($module);
        $this->bank('Caderno em rascunho', [['Matemática', 'Juros']], ['status' => 'draft']);

        $this->actingAs($student)
            ->get(route('questions.index'))
            ->assertOk()
            ->assertSee('Caderno de outro curso')
            ->assertDontSee('Caderno em rascunho');

        $this->actingAs($student)
            ->get(route('questions.show', $bank))
            ->assertOk();

        $question = $bank->questions()->first();

        $this->actingAs($student)
            ->postJson(route('questions.answer', $question), [
                'question_option_id' => $question->options()->where('is_correct', true)->value('id'),
            ])
            ->assertOk()
            ->assertJson(['is_correct' => true]);
    }

    public function test_show_filters_questions_by_answer_status_and_topic(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $bank = $this->bank('Caderno misto', [
            ['Matemática', 'Porcentagem'],
            ['Matemática', 'Juros Simples'],
            ['Matemática', 'Juros Simples'],
        ]);
        [$first, $second, $third] = $bank->questions()->get()->all();
        $this->answer($admin, $first, true);
        $this->answer($admin, $second, false);

        $this->actingAs($admin)->get(route('questions.show', [$bank, 'mostrar' => 'erradas']))
            ->assertOk()
            ->assertSee('id="questao-'.$second->id.'"', false)
            ->assertDontSee('id="questao-'.$first->id.'"', false)
            ->assertDontSee('id="questao-'.$third->id.'"', false);

        $this->actingAs($admin)->get(route('questions.show', [$bank, 'mostrar' => 'nao-respondidas']))
            ->assertSee('id="questao-'.$third->id.'"', false)
            ->assertDontSee('id="questao-'.$second->id.'"', false);

        $this->actingAs($admin)->get(route('questions.show', [$bank, 'assunto' => 'Porcentagem']))
            ->assertSee('id="questao-'.$first->id.'"', false)
            ->assertDontSee('id="questao-'.$second->id.'"', false);
    }

    public function test_exam_board_is_hidden_from_students_by_default(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $course = Course::factory()->create(['name' => 'Curso Alfa']);
        $student->courses()->attach($course->id, ['source' => 'manual']);
        $module = CourseModule::factory()->create(['course_id' => $course->id]);
        $this->bank('Caderno Porcentagem', [['Matemática', 'Porcentagem']], ['exam_board' => 'Vunesp'])->modules()->attach($module);
        $this->bank('Caderno Juros', [['Matemática', 'Juros']], ['exam_board' => 'FGV'])->modules()->attach($module);

        $this->actingAs($student)
            ->get(route('questions.index'))
            ->assertOk()
            ->assertDontSee('filter-banca', false)
            ->assertDontSee('>FGV</span>', false)
            ->assertDontSee('Filtre por matéria, assunto, curso, banca');

        // Filtro pela URL é ignorado e a busca não encontra cadernos pela banca.
        $this->actingAs($student)
            ->get(route('questions.index', ['banca' => 'FGV']))
            ->assertSee('Caderno Porcentagem')
            ->assertSee('Caderno Juros')
            ->assertDontSee('Banca:');

        $this->actingAs($student)
            ->get(route('questions.index', ['q' => 'fgv']))
            ->assertDontSee('Caderno Juros');

        config(['questions.show_exam_board' => true]);

        $this->actingAs($student)
            ->get(route('questions.index'))
            ->assertSee('filter-banca', false)
            ->assertSee('>FGV</span>', false);
    }
}
