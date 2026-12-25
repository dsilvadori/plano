<?php

namespace App\Filament\Resources\Questions;

use App\Filament\Resources\Questions\Pages\CreateQuestion;
use App\Filament\Resources\Questions\Pages\EditQuestion;
use App\Filament\Resources\Questions\Pages\ListQuestions;
use App\Jobs\GenerateQuestionCommentary;
use App\Models\Question;
use App\Models\QuestionBank;
use App\Models\QuestionTerm;
use App\Services\Questions\QuestionIndexer;
use App\Support\QuestionTextRenderer;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;

class QuestionResource extends Resource
{
    public const ORIGINS = ['authored' => 'Autoral (inédita)', 'exam' => 'Prova anterior'];

    protected static ?string $model = Question::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    protected static string|\UnitEnum|null $navigationGroup = 'Acadêmico';

    protected static ?string $modelLabel = 'Questão';

    protected static ?string $pluralModelLabel = 'Questões';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('question_bank_id')
                ->label('Banco')
                ->options(QuestionBank::query()->orderBy('title')->pluck('title', 'id'))
                ->searchable()
                ->preload()
                ->required(),
            TextInput::make('number')
                ->label('Número')
                ->numeric(),
            Select::make('status')
                ->label('Status')
                ->options([
                    'review' => 'Em revisão',
                    'published' => 'Publicada',
                    'draft' => 'Rascunho',
                    'archived' => 'Arquivada',
                ])
                ->default('review')
                ->required(),
            Select::make('type')
                ->label('Tipo')
                ->options([
                    'multiple_choice' => 'Múltipla escolha',
                    'true_false' => 'Certo/Errado',
                    'discursive' => 'Discursiva',
                ])
                ->default('multiple_choice')
                ->required(),
            TextInput::make('subject')
                ->label('Matéria')
                ->datalist(fn (): array => self::terms('subject')),
            TextInput::make('topic')
                ->label('Assunto')
                ->datalist(fn (): array => self::terms('topic')),
            TextInput::make('subtopic')
                ->label('Subassunto')
                ->datalist(fn (): array => self::terms('subtopic')),
            Section::make('Dados da prova')
                ->description('Banca, ano e concurso em branco: valem os do caderno.')
                ->schema(self::classificationFields())
                ->columns(3)
                ->collapsible()
                ->columnSpanFull(),
            Toggle::make('is_annulled')
                ->label('Questão anulada')
                ->helperText('Fica fora dos simulados e não conta no desempenho.'),
            Toggle::make('is_outdated')
                ->label('Questão desatualizada'),
            TextInput::make('source_reference')
                ->label('Origem/referência')
                ->columnSpanFull(),
            self::textEditor('support_text')
                ->label('Texto de apoio')
                ->helperText('Opcional. Texto, tabela ou trecho de lei exibido antes do enunciado.')
                ->columnSpanFull(),
            self::textEditor('statement')
                ->label('Enunciado')
                ->helperText('Use sublinhado ou destaque nas palavras que o enunciado mandar observar.')
                ->required()
                ->columnSpanFull(),
            FileUpload::make('metadata.image_urls')
                ->label('Imagens da questão')
                ->disk('public')
                ->directory('question-images')
                ->visibility('public')
                ->multiple()
                ->image()
                ->imageEditor()
                ->reorderable()
                ->getUploadedFileUsing(function (string $file, string|array|null $storedFileNames): ?array {
                    if (str_starts_with($file, 'http://') || str_starts_with($file, 'https://') || str_starts_with($file, '//')) {
                        return [
                            'name' => basename(parse_url($file, PHP_URL_PATH) ?: $file),
                            'size' => 0,
                            'type' => null,
                            'url' => $file,
                        ];
                    }

                    $path = str_starts_with($file, '/storage/')
                        ? substr($file, strlen('/storage/'))
                        : ltrim($file, '/');

                    if (! Storage::disk('public')->exists($path)) {
                        return null;
                    }

                    return [
                        'name' => (is_array($storedFileNames) ? ($storedFileNames[$file] ?? $storedFileNames[$path] ?? null) : $storedFileNames) ?? basename($path),
                        'size' => Storage::disk('public')->size($path),
                        'type' => Storage::disk('public')->mimeType($path),
                        'url' => url('/media/public/'.$path),
                    ];
                })
                ->helperText('Use para tirinhas, mapas, tabelas em imagem ou qualquer figura necessária para interpretar a questão.')
                ->columnSpanFull(),
            Select::make('metadata.image_position')
                ->label('Posição da imagem')
                ->options([
                    'after_statement' => 'Depois do enunciado',
                    'before_statement' => 'Antes do enunciado',
                ])
                ->default('after_statement')
                ->required(),
            Textarea::make('metadata.image_description')
                ->label('Descrição da imagem')
                ->helperText('Opcional. Use para observações, legenda ou acessibilidade.')
                ->rows(3)
                ->columnSpanFull(),
            Select::make('answer_key')
                ->label('Gabarito')
                ->options([
                    'a' => 'A',
                    'b' => 'B',
                    'c' => 'C',
                    'd' => 'D',
                    'e' => 'E',
                    'certo' => 'Certo',
                    'errado' => 'Errado',
                ])
                ->searchable(),
            self::textEditor('commentary')
                ->label('Comentário')
                ->helperText('Pode ser preenchido manualmente ou editado após geração por IA.')
                ->columnSpanFull(),
            TextInput::make('commentary_provider')
                ->label('Origem do comentário')
                ->helperText('Ex.: manual, gemini.')
                ->maxLength(255),
            self::textEditor('teacher_commentary')
                ->label('Comentário do professor')
                ->helperText('Opcional. Aparece separado do comentário explicativo.')
                ->columnSpanFull(),
            Repeater::make('options')
                ->label('Alternativas')
                ->relationship()
                ->schema([
                    TextInput::make('label')
                        ->label('Letra')
                        ->required()
                        ->maxLength(5),
                    self::textEditor('text')
                        ->label('Texto')
                        ->required(),
                    TextInput::make('sort_order')
                        ->label('Ordem')
                        ->numeric()
                        ->default(0),
                    Textarea::make('commentary')
                        ->label('Comentário da alternativa')
                        ->rows(2)
                        ->columnSpanFull(),
                ])
                ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => array_replace($data, ['text' => QuestionTextRenderer::toEditorHtml($data['text'] ?? null)]))
                ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => array_replace($data, ['is_correct' => false]))
                ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => array_replace($data, ['is_correct' => false]))
                ->columns(3)
                ->columnSpanFull(),
        ]);
    }

    /** @return array<int, \Filament\Schemas\Components\Component> */
    protected static function classificationFields(): array
    {
        return [
            TextInput::make('exam_board')->label('Banca')->datalist(fn (): array => self::terms('board'))->maxLength(255),
            TextInput::make('exam_year')->label('Ano')->numeric()->minValue(1900)->maxValue(2100),
            TextInput::make('exam_name')->label('Concurso')->datalist(fn (): array => self::terms('exam'))->maxLength(255),
            TextInput::make('institution')->label('Instituição ou órgão')->datalist(fn (): array => self::terms('institution'))->maxLength(255),
            TextInput::make('position')->label('Cargo')->datalist(fn (): array => self::terms('position'))->maxLength(255),
            Select::make('education_level')->label('Escolaridade')->options(QuestionIndexer::EDUCATION_LEVELS),
            TextInput::make('formation_area')->label('Área de formação')->datalist(fn (): array => self::terms('formation'))->maxLength(255),
            TextInput::make('practice_area')->label('Área de atuação')->datalist(fn (): array => self::terms('practice'))->maxLength(255),
            Select::make('difficulty')->label('Dificuldade')->options(QuestionIndexer::DIFFICULTIES),
            Select::make('origin')->label('Origem')->options(self::ORIGINS),
        ];
    }

    /** @return array<int, string> nomes já cadastrados, sugeridos ao digitar para não criar variações */
    protected static function terms(string $kind): array
    {
        return QuestionTerm::query()->where('kind', $kind)->orderBy('name')->limit(500)->distinct()->pluck('name')->all();
    }

    protected static function textEditor(string $name): RichEditor
    {
        return RichEditor::make($name)
            ->toolbarButtons([
                ['bold', 'italic', 'underline', 'highlight'],
                ['table'],
                ['clearFormatting', 'undo', 'redo'],
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('ID')->sortable()->searchable(),
                TextColumn::make('number')->label('Nº')->sortable()->toggleable(),
                TextColumn::make('bank.title')->label('Banco')->searchable()->sortable(),
                TextColumn::make('subject')->label('Matéria')->searchable()->toggleable(),
                TextColumn::make('topic')->label('Assunto')->searchable()->toggleable(),
                TextColumn::make('boardTerm.name')->label('Banca')->toggleable(),
                TextColumn::make('effective_year')->label('Ano')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('statement')
                    ->label('Enunciado')
                    ->formatStateUsing(fn (?string $state): string => QuestionTextRenderer::toPlainText($state))
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('answer_key')->label('Gabarito')->badge(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'review' => 'Revisão',
                        'published' => 'Publicada',
                        'draft' => 'Rascunho',
                        'archived' => 'Arquivada',
                        default => $state,
                    }),
            ])
            ->filters([
                SelectFilter::make('question_bank_id')
                    ->label('Banco')
                    ->options(QuestionBank::query()->orderBy('title')->pluck('title', 'id')),
                SelectFilter::make('status')
                    ->options([
                        'review' => 'Em revisão',
                        'published' => 'Publicada',
                        'draft' => 'Rascunho',
                        'archived' => 'Arquivada',
                    ]),
                SelectFilter::make('subject_id')
                    ->label('Matéria')
                    ->options(fn (): array => QuestionTerm::options('subject'))
                    ->searchable(),
                SelectFilter::make('board_id')
                    ->label('Banca')
                    ->options(fn (): array => QuestionTerm::options('board'))
                    ->searchable(),
                SelectFilter::make('origin')->label('Origem')->options(self::ORIGINS),
                TernaryFilter::make('is_annulled')->label('Anulada'),
                TernaryFilter::make('is_outdated')->label('Desatualizada'),
                Filter::make('duplicates')
                    ->label('Possíveis duplicadas')
                    ->query(fn (Builder $query): Builder => $query
                        ->whereIn('content_hash', Question::query()->toBase()
                            ->select('content_hash')->whereNotNull('content_hash')
                            ->groupBy('content_hash')->havingRaw('count(*) > 1'))
                        ->reorder('content_hash')),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkEdit')
                        ->label('Editar em massa')
                        ->icon('heroicon-o-pencil')
                        ->modalDescription('Só os campos preenchidos são alterados nas questões selecionadas.')
                        ->form([
                            TextInput::make('subject')->label('Matéria')->datalist(fn (): array => self::terms('subject')),
                            TextInput::make('topic')->label('Assunto')->datalist(fn (): array => self::terms('topic')),
                            TextInput::make('subtopic')->label('Subassunto')->datalist(fn (): array => self::terms('subtopic')),
                            ...self::classificationFields(),
                            Select::make('is_annulled')->label('Anulada')->options([1 => 'Sim', 0 => 'Não']),
                            Select::make('is_outdated')->label('Desatualizada')->options([1 => 'Sim', 0 => 'Não']),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $data = array_filter($data, fn (mixed $value): bool => filled($value));
                            $records->loadMissing('bank')->each->update($data);

                            Notification::make()->title($records->count().' questão(ões) atualizada(s).')->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('generateCommentaries')
                        ->label('Gerar comentários com IA')
                        ->icon('heroicon-o-sparkles')
                        ->requiresConfirmation()
                        ->modalHeading('Gerar comentários em massa')
                        ->modalDescription('As questões selecionadas serão enviadas para a fila. Os comentários continuarão editáveis pelo admin após a geração.')
                        ->action(function (Collection $records): void {
                            $queued = 0;
                            $skipped = 0;

                            foreach ($records as $question) {
                                if (blank($question->answer_key)) {
                                    $skipped++;

                                    continue;
                                }

                                GenerateQuestionCommentary::dispatch($question->id);

                                $queued++;
                            }

                            $notification = Notification::make()
                                ->title($queued > 0 ? 'Comentários enviados para geração.' : 'Nenhuma questão foi enviada.')
                                ->body("Enfileiradas: {$queued}. Sem gabarito: {$skipped}.");

                            ($queued > 0 ? $notification->success() : $notification->warning())->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('publish')
                        ->label('Publicar selecionadas')
                        ->icon('heroicon-o-eye')
                        ->requiresConfirmation()
                        ->action(fn (Collection $records) => $records->each->update(['status' => 'published']))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('review')
                        ->label('Enviar para revisão')
                        ->icon('heroicon-o-pencil-square')
                        ->requiresConfirmation()
                        ->action(fn (Collection $records) => $records->each->update(['status' => 'review']))
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuestions::route('/'),
            'create' => CreateQuestion::route('/create'),
            'edit' => EditQuestion::route('/{record}/edit'),
        ];
    }
}
