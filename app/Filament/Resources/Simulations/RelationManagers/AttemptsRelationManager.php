<?php

namespace App\Filament\Resources\Simulations\RelationManagers;

use App\Models\SimulationAttempt;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AttemptsRelationManager extends RelationManager
{
    protected static string $relationship = 'attempts';

    protected static ?string $title = 'Resultados dos participantes';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->columns([
                TextColumn::make('user.name')->label('Aluno')->searchable(),
                TextColumn::make('number')->label('Tentativa'),
                TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'finished' ? 'Concluído' : 'Em andamento')
                    ->color(fn (string $state): string => $state === 'finished' ? 'success' : 'warning'),
                TextColumn::make('correct')->label('Acertos')->sortable()
                    ->formatStateUsing(fn (int $state, SimulationAttempt $record): string => $record->isFinished() ? "{$state}/{$record->total}" : '—'),
                TextColumn::make('percentage')->label('Aproveitamento')
                    ->state(fn (SimulationAttempt $record): string => $record->isFinished() ? $record->percentage().'%' : '—'),
                TextColumn::make('blank')->label('Em branco')
                    ->formatStateUsing(fn (int $state, SimulationAttempt $record): string => $record->isFinished() ? (string) $state : '—'),
                TextColumn::make('elapsed_seconds')->label('Tempo')
                    ->state(fn (SimulationAttempt $record): string => gmdate('H:i:s', $record->usedSeconds())),
                TextColumn::make('finished_at')->label('Concluído em')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->sortable(),
            ])
            ->defaultSort('finished_at', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Situação')->options(['finished' => 'Concluído', 'in_progress' => 'Em andamento']),
            ]);
    }
}
