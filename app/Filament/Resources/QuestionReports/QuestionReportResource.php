<?php

namespace App\Filament\Resources\QuestionReports;

use App\Filament\Resources\QuestionReports\Pages\EditQuestionReport;
use App\Filament\Resources\QuestionReports\Pages\ListQuestionReports;
use App\Filament\Resources\Questions\QuestionResource;
use App\Models\QuestionReport;
use App\Support\QuestionTextRenderer;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class QuestionReportResource extends Resource
{
    protected static ?string $model = QuestionReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|\UnitEnum|null $navigationGroup = 'Acadêmico';

    protected static ?string $modelLabel = 'Erro reportado';

    protected static ?string $pluralModelLabel = 'Erros reportados';

    public static function getNavigationBadge(): ?string
    {
        return (string) QuestionReport::query()->where('status', 'open')->count() ?: null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Placeholder::make('student')->label('Aluno')
                ->content(fn (QuestionReport $record): string => $record->user->name.' <'.$record->user->email.'>'),
            Placeholder::make('reason')->label('Motivo')
                ->content(fn (QuestionReport $record): string => QuestionReport::REASONS[$record->reason] ?? $record->reason),
            Placeholder::make('statement')->label('Questão')
                ->content(fn (QuestionReport $record): string => '#'.$record->question_id.' · '.QuestionTextRenderer::toPlainText($record->question->statement))
                ->columnSpanFull(),
            Placeholder::make('message')->label('Mensagem do aluno')
                ->content(fn (QuestionReport $record): string => $record->message ?: '—')
                ->columnSpanFull(),
            Select::make('status')->label('Situação')->options(QuestionReport::STATUSES)->required(),
            Textarea::make('admin_note')->label('Observação interna')->rows(3)->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'question', 'resolver']))
            ->columns([
                TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state): string => QuestionReport::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'open' => 'warning', 'resolved' => 'success', default => 'gray',
                    }),
                TextColumn::make('question_id')->label('Questão')->prefix('#')->searchable()->sortable(),
                TextColumn::make('question.subject')->label('Matéria')->toggleable(),
                TextColumn::make('reason')->label('Motivo')
                    ->formatStateUsing(fn (string $state): string => QuestionReport::REASONS[$state] ?? $state),
                TextColumn::make('message')->label('Mensagem')->limit(60)->searchable(),
                TextColumn::make('user.name')->label('Aluno')->searchable(),
                TextColumn::make('resolver.name')->label('Tratado por')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Enviado em')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Situação')->options(QuestionReport::STATUSES)->default('open'),
                SelectFilter::make('reason')->label('Motivo')->options(QuestionReport::REASONS),
            ])
            ->recordActions([
                Action::make('question')
                    ->label('Abrir questão')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->visible(fn (QuestionReport $record): bool => ! $record->question->trashed())
                    ->url(fn (QuestionReport $record): string => QuestionResource::getUrl('edit', ['record' => $record->question_id]), shouldOpenInNewTab: true),
                EditAction::make()->label('Tratar'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuestionReports::route('/'),
            'edit' => EditQuestionReport::route('/{record}/edit'),
        ];
    }
}
