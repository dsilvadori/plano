<?php

namespace Tests\Feature;

use App\Filament\Resources\QuestionBanks\Pages\ListQuestionBanks;
use App\Models\Question;
use App\Models\QuestionAttempt;
use App\Models\QuestionBank;
use App\Models\User;
use App\Services\QuestionJsonTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class QuestionJsonTransferTest extends TestCase
{
    use RefreshDatabase;

    protected function makeBank(): QuestionBank
    {
        $bank = QuestionBank::query()->create([
            'title' => '01 - Crase',
            'status' => 'published',
            'source_type' => 'xlsx',
            'exam_board' => 'VUNESP',
            'exam_year' => 2024,
            'exam_name' => 'Prefeitura de Santos',
        ]);

        $multiple = Question::query()->create([
            'question_bank_id' => $bank->id,
            'number' => 1,
            'subject' => 'Língua Portuguesa',
            'topic' => 'Crase',
            'statement' => 'Assinale a alternativa com crase correta.',
            'type' => 'multiple_choice',
            'answer_key' => 'b',
            'commentary' => 'A crase ocorre antes de palavra feminina.',
            'status' => 'published',
        ]);
        foreach (['a' => 'Vou à pé.', 'b' => 'Vou à escola.', 'c' => 'Vou à Roma.'] as $label => $text) {
            $multiple->options()->create(['label' => $label, 'text' => $text]);
        }
        $multiple->syncCorrectOptionsFromAnswerKey();

        $trueFalse = Question::query()->create([
            'question_bank_id' => $bank->id,
            'number' => 2,
            'subject' => 'Língua Portuguesa',
            'topic' => 'Crase',
            'statement' => 'Há crase em "Entreguei o livro à Maria".',
            'type' => 'true_false',
            'answer_key' => 'certo',
            'status' => 'published',
        ]);
        $trueFalse->options()->create(['label' => 'c', 'text' => 'Certo']);
        $trueFalse->options()->create(['label' => 'e', 'text' => 'Errado']);
        $trueFalse->syncCorrectOptionsFromAnswerKey();

        return $bank;
    }

    public function test_export_contains_banks_questions_options_answer_and_commentary(): void
    {
        $this->makeBank();

        $export = app(QuestionJsonTransfer::class)->export();

        $this->assertSame(QuestionJsonTransfer::FORMAT, $export['formato']);
        $this->assertSame(2, $export['total_questoes']);
        $bank = $export['cadernos'][0];
        $this->assertSame(['01 - Crase', 'VUNESP', 2024, 'Prefeitura de Santos'], [$bank['titulo'], $bank['banca'], $bank['ano'], $bank['concurso']]);
        $this->assertSame('multipla_escolha', $bank['questoes'][0]['tipo']);
        $this->assertSame(['letra' => 'b', 'texto' => 'Vou à escola.'], $bank['questoes'][0]['alternativas'][1]);
        $this->assertSame('b', $bank['questoes'][0]['gabarito']);
        $this->assertSame('A crase ocorre antes de palavra feminina.', $bank['questoes'][0]['comentario']);
        $this->assertSame('certo_errado', $bank['questoes'][1]['tipo']);
        $this->assertSame('certo', $bank['questoes'][1]['gabarito']);
    }

    public function test_exported_json_imports_back_into_an_empty_platform(): void
    {
        $json = app(QuestionJsonTransfer::class)->exportToJson([$this->makeBank()]);
        QuestionBank::query()->forceDelete();

        $summary = app(QuestionJsonTransfer::class)->importJson($json, publish: true);

        $this->assertSame(1, $summary['banks_created']);
        $this->assertSame(2, $summary['questions_created']);
        $bank = QuestionBank::query()->with('questions.options')->sole();
        $this->assertSame(['01 - Crase', 'VUNESP', 2024, 'Prefeitura de Santos', 'published'], [$bank->title, $bank->exam_board, $bank->exam_year, $bank->exam_name, $bank->status]);
        $this->assertSame('b', $bank->questions[0]->options->firstWhere('is_correct', true)->label);
        $this->assertSame('c', $bank->questions[1]->options->firstWhere('is_correct', true)->label);
        $this->assertSame('A crase ocorre antes de palavra feminina.', $bank->questions[0]->commentary);
    }

    public function test_reimport_updates_questions_without_duplicating_or_losing_student_answers(): void
    {
        $bank = $this->makeBank();
        $question = $bank->questions()->first();
        $student = User::factory()->create(['role' => 'student']);
        $attempt = QuestionAttempt::query()->create([
            'user_id' => $student->id,
            'question_id' => $question->id,
            'question_option_id' => $question->options()->where('label', 'b')->value('id'),
            'answer_label' => 'b',
            'is_correct' => true,
            'answered_at' => now(),
        ]);

        $export = app(QuestionJsonTransfer::class)->export();
        $export['cadernos'][0]['questoes'][0]['comentario'] = 'Comentário revisado.';
        $export['cadernos'][0]['questoes'][] = [
            'materia' => 'Língua Portuguesa',
            'assunto' => 'Crase',
            'enunciado' => 'Questão nova sem número.',
            'alternativas' => ['a' => 'Um', 'b' => 'Dois'],
            'gabarito' => 'A',
        ];

        $summary = app(QuestionJsonTransfer::class)->import($export);

        $this->assertSame([0, 1, 1, 2], [$summary['banks_created'], $summary['banks_updated'], $summary['questions_created'], $summary['questions_updated']]);
        $this->assertSame(3, $bank->questions()->count());
        $this->assertSame('Comentário revisado.', $question->fresh()->commentary);
        $this->assertSame(3, $bank->questions()->where('statement', 'Questão nova sem número.')->value('number'));
        $this->assertSame($question->options()->where('label', 'b')->value('id'), $attempt->fresh()->question_option_id);
        $this->assertSame('published', $bank->fresh()->status);
    }

    public function test_flat_question_list_with_portuguese_keys_is_grouped_into_draft_banks(): void
    {
        $json = json_encode([
            [
                'caderno' => 'Porcentagem - Básico',
                'banca' => 'ibam',
                'concurso' => 'Prefeitura de Osasco',
                'materia' => 'Matemática',
                'assunto' => 'Porcentagem',
                'enunciado' => 'Quanto é 10% de 200?',
                'alternativas' => ['10', '20', '30'],
                'gabarito' => 'b',
            ],
            [
                'materia' => 'Direito Constitucional',
                'assunto' => 'Direitos Fundamentais',
                'enunciado' => 'Todos são iguais perante a lei.',
                'gabarito' => 'Certo',
            ],
            [
                'materia' => 'Direito Constitucional',
                'assunto' => 'Direitos Fundamentais',
                'enunciado' => '',
                'gabarito' => 'Errado',
            ],
            [
                'materia' => 'Matemática',
                'enunciado' => 'Sem alternativas suficientes',
                'alternativas' => [['letra' => 'a', 'texto' => 'Só uma']],
                'gabarito' => 'a',
            ],
        ]);

        $summary = app(QuestionJsonTransfer::class)->importJson($json);

        $this->assertSame(3, $summary['banks_created']);
        $this->assertSame(2, $summary['questions_created']);
        $this->assertCount(2, $summary['skipped']);

        $percentage = QuestionBank::query()->where('title', 'Porcentagem - Básico')->sole();
        $this->assertSame(['IBAM', 'Prefeitura de Osasco', 'draft'], [$percentage->exam_board, $percentage->exam_name, $percentage->status]);
        $this->assertSame('20', $percentage->questions()->first()->options()->where('is_correct', true)->value('text'));

        $constitutional = QuestionBank::query()->where('title', 'Direito Constitucional - Direitos Fundamentais')->sole();
        $question = $constitutional->questions()->sole();
        $this->assertSame(['true_false', 'certo', 'published'], [$question->type, $question->answer_key, $question->status]);
    }

    public function test_question_without_valid_answer_key_goes_to_review(): void
    {
        app(QuestionJsonTransfer::class)->import(['questoes' => [[
            'caderno' => 'Sem gabarito',
            'enunciado' => 'Qual é a capital?',
            'alternativas' => ['Lima', 'Quito'],
            'gabarito' => 'z',
        ]]]);

        $this->assertSame('review', Question::query()->sole()->status);
    }

    public function test_invalid_json_is_rejected(): void
    {
        $this->expectExceptionMessage('JSON inválido');

        app(QuestionJsonTransfer::class)->importJson('{"cadernos": [');
    }

    public function test_admin_can_export_and_import_json_from_the_question_bank_list(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $json = app(QuestionJsonTransfer::class)->exportToJson([$this->makeBank()]);
        QuestionBank::query()->forceDelete();

        Livewire::test(ListQuestionBanks::class)
            ->callAction('importJson', data: [
                'file' => UploadedFile::fake()->createWithContent('questoes.json', $json),
                'publish' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(2, Question::query()->count());
        $this->assertSame('published', QuestionBank::query()->sole()->status);

        Livewire::test(ListQuestionBanks::class)
            ->callAction('exportJson')
            ->assertFileDownloaded();
    }

    public function test_artisan_commands_export_and_import_json(): void
    {
        $this->makeBank();
        $path = tempnam(sys_get_temp_dir(), 'questoes').'.json';

        $this->artisan('questions:export-json', ['path' => $path])->assertSuccessful();
        QuestionBank::query()->forceDelete();

        $this->artisan('questions:import-json', ['path' => $path, '--publish' => true])
            ->expectsOutputToContain('Questões: 2 nova(s), 0 atualizada(s).')
            ->assertSuccessful();

        $this->assertSame(2, Question::query()->count());
        @unlink($path);
    }
}
