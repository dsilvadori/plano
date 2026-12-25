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
        $questionType = $attributes['question_type'] ?? 'multiple_choice';
        unset($attributes['question_type']);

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
                'type' => $questionType,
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
            ->get(route('questions.banks'))
            ->assertOk()
            ->assertSee('Língua Portuguesa <span class="opacity-70">(2)</span>', false)
            ->assertSee('Crase e regência')
            ->assertSee('Frações I');

        $this->actingAs($admin)
            ->get(route('questions.banks', ['materia' => 'Língua Portuguesa']))
            ->assertOk()
            ->assertSee('Crase e regência')
            ->assertSee('Substantivos')
            ->assertDontSee('Frações I');

        $this->actingAs($admin)
            ->get(route('questions.banks', ['assunto' => 'Operações com Frações']))
            ->assertOk()
            ->assertSee('Frações I')
            ->assertDontSee('Crase e regência');
    }

    public function test_index_groups_banks_by_subject_and_then_by_topic_in_natural_order(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $this->bank('10 - Crase avançada', [['Língua Portuguesa', 'Crase']]);
        $this->bank('2 - Crase básica', [['Língua Portuguesa (Português)', 'Crase']]);
        $this->bank('1 - Substantivo', [['Língua Portuguesa', 'Classes de Palavras']]);
        $this->bank('Porcentagem I', [['Matemática', 'Porcentagem']]);

        $html = $this->actingAs($student)
            ->get(route('questions.banks'))
            ->assertOk()
            ->assertSee('data-question-subject="lingua portuguesa"', false)
            ->assertSee('data-question-subject="matematica"', false)
            ->assertSeeInOrder(['Língua Portuguesa', 'Classes de Palavras', '1 - Substantivo', 'Crase', '2 - Crase básica', '10 - Crase avançada', 'Matemática', 'Porcentagem I'])
            ->getContent();

        // Sem filtro, as matérias começam recolhidas; com filtro, abertas.
        $this->assertDoesNotMatchRegularExpression('/data-question-subject="matematica"\s+open/', $html);

        $filtered = $this->actingAs($student)
            ->get(route('questions.banks', ['materia' => 'Matemática']))
            ->getContent();

        $this->assertMatchesRegularExpression('/data-question-subject="matematica"\s+open/', $filtered);
    }

    public function test_index_search_matches_topics_and_exam_metadata(): void
    {
        config(['questions.show_exam_board' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->bank('Caderno A', [['Informática', 'Windows 10']], ['exam_board' => 'vunesp', 'exam_name' => 'Gabaritando Contagem']);
        $this->bank('Caderno B', [['Matemática', 'Porcentagem']], ['exam_board' => 'fgv']);

        $this->actingAs($admin)
            ->get(route('questions.banks', ['q' => 'windows']))
            ->assertSee('Caderno A')
            ->assertDontSee('Caderno B');

        $this->actingAs($admin)
            ->get(route('questions.banks', ['banca' => 'FGV']))
            ->assertSee('Caderno B')
            ->assertDontSee('Caderno A');

        $this->actingAs($admin)
            ->get(route('questions.banks', ['concurso' => 'Gabaritando Contagem']))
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

        $this->actingAs($admin)->get(route('questions.banks', ['situacao' => 'nao-iniciados']))
            ->assertSee('Nunca aberto')->assertDontSee('Metade feita')->assertDontSee('Tudo feito');

        $this->actingAs($admin)->get(route('questions.banks', ['situacao' => 'em-andamento']))
            ->assertSee('Metade feita')->assertDontSee('Nunca aberto')->assertDontSee('Tudo feito');

        $this->actingAs($admin)->get(route('questions.banks', ['situacao' => 'concluidos']))
            ->assertSee('Tudo feito')->assertDontSee('Metade feita');

        $this->actingAs($admin)->get(route('questions.banks', ['situacao' => 'com-erros']))
            ->assertSee('Metade feita')
            ->assertSee('Revisar 1 erro(s)')
            ->assertDontSee('Tudo feito');

        $this->assertNotNull($untouched);
    }

    public function test_index_filters_by_question_type_and_labels_each_bank(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $this->bank('Caderno de alternativas', [['Matemática', 'Porcentagem']]);
        $this->bank('Caderno de certo ou errado', [['Matemática', 'Juros']], ['question_type' => 'true_false']);

        $this->actingAs($student)
            ->get(route('questions.banks'))
            ->assertOk()
            ->assertSee('filter-tipo', false)
            ->assertDontSee('filter-curso', false)
            ->assertSee('Certo ou errado (1)')
            ->assertSee('Múltipla escolha (1)');

        $this->actingAs($student)
            ->get(route('questions.banks', ['tipo' => 'multipla-escolha']))
            ->assertSee('Caderno de alternativas')
            ->assertDontSee('Caderno de certo ou errado');

        $this->actingAs($student)
            ->get(route('questions.banks', ['tipo' => 'certo-errado']))
            ->assertSee('Caderno de certo ou errado')
            ->assertDontSee('Caderno de alternativas');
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
            ->get(route('questions.banks'))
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

    public function test_bank_saves_exam_board_uppercased_and_trims_exam_name(): void
    {
        $bank = QuestionBank::query()->create([
            'title' => 'Caderno',
            'status' => 'published',
            'source_type' => 'xlsx',
            'exam_board' => '  vunesp ',
            'exam_name' => ' Prefeitura de Santos  -  Oficial ',
        ]);

        $this->assertSame('VUNESP', $bank->fresh()->exam_board);
        $this->assertSame('Prefeitura de Santos - Oficial', $bank->fresh()->exam_name);

        $bank->update(['exam_board' => '', 'exam_name' => '']);

        $this->assertNull($bank->fresh()->exam_board);
        $this->assertNull($bank->fresh()->exam_name);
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

    public function test_exam_board_is_shown_and_filterable_by_default_and_can_be_hidden(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $this->bank('Caderno Porcentagem', [['Matemática', 'Porcentagem']], ['exam_board' => 'vunesp']);
        $this->bank('Caderno Juros', [['Matemática', 'Juros']], ['exam_board' => 'VUNESP']);
        $this->bank('Caderno Frações', [['Matemática', 'Frações']], ['exam_board' => 'Quadrix']);

        // Variações de caixa viram uma só banca.
        $this->actingAs($student)
            ->get(route('questions.banks'))
            ->assertOk()
            ->assertSee('filter-banca', false)
            ->assertSee('VUNESP (2)')
            ->assertSee('>QUADRIX</span>', false);

        $this->actingAs($student)
            ->get(route('questions.banks', ['banca' => 'VUNESP']))
            ->assertSee('Caderno Porcentagem')
            ->assertSee('Caderno Juros')
            ->assertDontSee('Caderno Frações');

        config(['questions.show_exam_board' => false]);

        // Oculta: filtro pela URL é ignorado e a busca não encontra cadernos pela banca.
        $this->actingAs($student)
            ->get(route('questions.banks', ['banca' => 'QUADRIX']))
            ->assertDontSee('filter-banca', false)
            ->assertSee('Caderno Porcentagem')
            ->assertSee('Caderno Frações')
            ->assertDontSee('Banca:');

        $this->actingAs($student)
            ->get(route('questions.banks', ['q' => 'quadrix']))
            ->assertDontSee('Caderno Frações');
    }
}
