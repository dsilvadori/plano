<?php

namespace App\Filament\Resources\Simulations\RelationManagers;

use App\Models\Question;
use App\Models\QuestionTerm;
use App\Models\Simulation;
use App\Services\Questions\QuestionFilters;
use App\Services\Questions\QuestionIndexer;
use App\Services\Questions\QuestionSearch;
use App\Services\Questions\SimulationBuilder;
use App\Support\QuestionTextRenderer;
use Filament\Actions\Action;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class QuestionsRelationManager extends RelationManager
{
    protected static string $relationship = 'questions';

    protected static ?string $title = 'Questões';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitle(fn (Question $record): string => self::label($record))
            ->columns([
                TextColumn::make('position')->label('Ordem')->state(fn (Question $record): int => (int) $record->pivot->position),
                TextColumn::make('id')->label('ID')->prefix('#'),
                TextColumn::make('subjectTerm.name')->label('Matéria'),
                TextColumn::make('topicTerm.name')->label('Assunto'),
                TextColumn::make('statement')->label('Enunciado')
                    ->formatStateUsing(fn (?string $state): string => QuestionTextRenderer::toPlainText($state))->limit(90),
                TextColumn::make('answer_key')->label('Gabarito')->badge(),
            ])
            ->paginated([25, 50, 100])
            ->headerActions([
                Action::make('draw')
                    ->label('Sortear por filtros')
                    ->icon('heroicon-o-sparkles')
                    ->modalHeading('Sortear questões do banco')
                    ->modalDescription('As sorteadas são acrescentadas às que já estão no simulado, sem repetir.')
                    ->form([
                        Repeater::make('blocks')
                            ->label('Matérias e quantidades')
                            ->schema([
                                Select::make('materia')->label('Matéria')->options(fn (): array => QuestionTerm::options('subject'))->searchable()->live()->required(),
                                TextInput::make('quantity')->label('Quantidade')->numeric()->minValue(1)->maxValue(Simulation::MAX_QUESTIONS)->default(10)->required(),
                                Select::make('assunto')->label('Assuntos')->multiple()->searchable()
                                    ->options(fn (Get $get): array => $get('materia') ? QuestionTerm::options('topic', (int) $get('materia')) : []),
                                Select::make('banca')->label('Bancas')->multiple()->searchable()->options(fn (): array => QuestionTerm::options('board')),
                                Select::make('escolaridade')->label('Escolaridade')->multiple()->options(QuestionIndexer::EDUCATION_LEVELS),
                                Select::make('dificuldade')->label('Dificuldade')->multiple()->options(QuestionIndexer::DIFFICULTIES),
                            ])
                            ->columns(2)
                            ->minItems(1)
                            ->maxItems(20)
                            ->addActionLabel('Adicionar matéria'),
                    ])
                    ->action(function (array $data, SimulationBuilder $builder): void {
                        $blocks = array_map(fn (array $block): array => [
                            'filters' => array_diff_key($block, ['quantity' => true]),
                            'quantity' => (int) $block['quantity'],
                        ], array_values($data['blocks']));
                        $draw = $builder->draw(auth()->user(), $blocks, [], $this->questionIds());
                        $requested = array_sum(array_column($blocks, 'quantity'));

                        $this->addQuestions($draw['ids'], $requested);
                    }),
                Action::make('add')
                    ->label('Escolher questões')
                    ->icon('heroicon-o-plus')
                    ->form([
                        Select::make('questions')
                            ->label('Questões')
                            ->helperText('Procure pelo número da questão ou por palavras do enunciado, da matéria ou do assunto.')
                            ->multiple()
                            ->searchable()
                            ->required()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchQuestions($search))
                            ->getOptionLabelsUsing(fn (array $values): array => Question::query()->whereKey($values)->get()
                                ->mapWithKeys(fn (Question $question): array => [$question->id => self::label($question)])->all()),
                    ])
                    ->action(fn (array $data) => $this->addQuestions(array_map('intval', $data['questions']), count($data['questions']))),
            ])
            ->recordActions([
                DetachAction::make()->label('Retirar'),
            ])
            ->toolbarActions([
                DetachBulkAction::make()->label('Retirar selecionadas'),
            ]);
    }

    protected static function label(Question $question): string
    {
        return "#{$question->id} · ".collect([$question->subject, $question->topic])->filter()->implode(' › ').' · '
            .Str::limit(QuestionTextRenderer::toPlainText($question->statement), 90);
    }

    /** @return array<int, string> */
    protected function searchQuestions(string $search): array
    {
        $filters = QuestionFilters::from(['q' => $search]);

        return app(QuestionSearch::class)->query(auth()->user(), $filters)
            ->gradable()
            ->whereNotIn('questions.id', $this->questionIds())
            ->limit(30)->get()
            ->mapWithKeys(fn (Question $question): array => [$question->id => self::label($question)])->all();
    }

    /** @return array<int, int> */
    protected function questionIds(): array
    {
        return $this->getOwnerRecord()->questions()->pluck('questions.id')->all();
    }

    /** @param  array<int, int>  $ids */
    protected function addQuestions(array $ids, int $requested): void
    {
        $current = $this->questionIds();
        $new = array_slice(array_values(array_diff($ids, $current)), 0, max(0, Simulation::MAX_QUESTIONS - count($current)));
        // Só entram questões publicadas, com gabarito e não anuladas.
        $new = array_values(array_intersect($new, Question::query()->gradable()->whereKey($new)->pluck('id')->all()));
        $this->getOwnerRecord()->syncQuestions([...$current, ...$new]);
        $added = count($new);

        Notification::make()
            ->title("{$added} questão(ões) adicionada(s).")
            ->body($added < $requested ? "Você pediu {$requested}; não havia mais questões disponíveis com esses critérios (limite de ".Simulation::MAX_QUESTIONS.' por simulado).' : null)
            ->status($added < $requested ? 'warning' : 'success')
            ->send();
    }
}
