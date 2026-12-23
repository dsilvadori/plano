<?php

namespace App\Filament\Resources\Simulations;

use App\Filament\Resources\Simulations\Pages\CreateSimulation;
use App\Filament\Resources\Simulations\Pages\EditSimulation;
use App\Filament\Resources\Simulations\Pages\ListSimulations;
use App\Filament\Resources\Simulations\RelationManagers\AttemptsRelationManager;
use App\Filament\Resources\Simulations\RelationManagers\QuestionsRelationManager;
use App\Models\Simulation;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Simulados da equipe. No painel do professor, cada um vê e edita só os seus. */
class SimulationResource extends Resource
{
    public const STATUSES = ['draft' => 'Rascunho', 'published' => 'Publicado'];

    protected static ?string $model = Simulation::class;

    protected static ?string $slug = 'simulados';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'Acadêmico';

    protected static ?string $modelLabel = 'Simulado';

    protected static ?string $pluralModelLabel = 'Simulados dos professores';

    protected static ?string $recordTitleAttribute = 'title';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('kind', 'teacher')
            ->when(! auth()->user()?->isAdmin(), fn (Builder $query) => $query->where('user_id', auth()->id()));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('Nome')->required()->maxLength(150),
            TextInput::make('target_exam')->label('Concurso')->maxLength(150),
            Textarea::make('description')->label('Instruções para o aluno')->rows(3)->maxLength(3000)->columnSpanFull(),
            Select::make('courses')
                ->label('Cursos')
                ->relationship('courses', 'name', fn (Builder $query) => $query->orderBy('name'))
                ->multiple()
                ->searchable()
                ->preload()
                ->helperText('Só alunos com acesso a um destes cursos veem o simulado. Em branco: todos os alunos.')
                ->columnSpanFull(),
            TextInput::make('duration_minutes')->label('Duração (minutos)')->numeric()->minValue(1)->maxValue(600)
                ->helperText('Em branco: sem limite de tempo.'),
            Select::make('status')->label('Situação')->options(self::STATUSES)->default('draft')->required()
                ->helperText('Publique depois de escolher as questões.'),
            self::dateTime('available_from')->label('Disponível a partir de')->helperText('Em branco: assim que for publicado.'),
            self::dateTime('available_until')->label('Disponível até')->after('available_from')->helperText('Em branco: sem data de encerramento.'),
            self::dateTime('answers_release_at')->label('Liberar gabarito e resultado em')->helperText('Em branco: assim que o aluno finalizar.'),
            Toggle::make('shuffle')->label('Embaralhar a ordem das questões')->default(true),
            Toggle::make('can_pause')->label('Pausar o cronômetro quando o aluno sair')->default(false)
                ->helperText('Desligado: o tempo corre desde o início, como em uma prova real.'),
        ]);
    }

    protected static function dateTime(string $name): DateTimePicker
    {
        return DateTimePicker::make($name)->native(false)->seconds(false)->displayFormat('d/m/Y H:i')->timezone('America/Sao_Paulo');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->label('Simulado')->searchable()->sortable(),
                TextColumn::make('courses.name')->label('Cursos')->badge()->limitList(2)->placeholder('Todos'),
                TextColumn::make('questions_count')->label('Questões')->counts('questions'),
                TextColumn::make('attempts_count')->label('Realizações')->counts('attempts'),
                TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === 'published' ? 'success' : 'gray'),
                TextColumn::make('available_from')->label('Disponível em')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->sortable(),
                TextColumn::make('user.name')->label('Criado por')->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Situação')->options(self::STATUSES),
                SelectFilter::make('courses')->label('Curso')->relationship('courses', 'name')->searchable(),
            ])
            ->recordActions([
                EditAction::make()->label('Abrir'),
                DeleteAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [QuestionsRelationManager::class, AttemptsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSimulations::route('/'),
            'create' => CreateSimulation::route('/create'),
            'edit' => EditSimulation::route('/{record}/edit'),
        ];
    }
}
