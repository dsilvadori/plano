<?php

namespace App\Filament\Resources\CourseTrials\Tables;

use App\Filament\Resources\Users\UserResource;
use App\Models\CourseTrial;
use App\Support\Cpf;
use App\Support\Phone;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CourseTrialsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'course'])->withCount([
                'usages as lessons_opened' => fn (Builder $q) => $q->where('kind', 'lesson'),
                'usages as questions_answered' => fn (Builder $q) => $q->where('kind', 'question'),
            ]))
            ->defaultSort('started_at', 'desc')
            ->emptyStateHeading('Nenhum teste grátis ainda')
            ->emptyStateDescription('Os alunos aparecem aqui quando começam o teste de 7 dias.')
            ->columns([
                TextColumn::make('user.name')
                    ->label('Aluno')
                    ->placeholder('Conta apagada')
                    ->description(fn (CourseTrial $record): ?string => $record->user?->email)
                    ->searchable(['name', 'email']),
                TextColumn::make('user.phone')
                    ->label('Telefone/WhatsApp')
                    ->formatStateUsing(fn (?string $state): string => Phone::format($state))
                    ->url(fn (CourseTrial $record): ?string => Phone::whatsappUrl($record->user?->phone), shouldOpenInNewTab: true)
                    ->color('success')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('cpf')
                    ->label('CPF')
                    ->formatStateUsing(fn (?string $state): string => Cpf::format($state))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('course.name')
                    ->label('Curso testado')
                    ->placeholder('Curso removido')
                    ->wrap(),
                TextColumn::make('status')
                    ->label('Situação')
                    ->badge()
                    ->state(fn (CourseTrial $record): string => match (true) {
                        (bool) $record->user?->trial_demo => 'Demonstração',
                        $record->hasConverted() => 'Comprou',
                        $record->isActive() => 'Em teste · '.$record->daysLeft().' dia(s)',
                        default => 'Encerrado',
                    })
                    ->color(fn (string $state): string => match (true) {
                        $state === 'Comprou' => 'success',
                        $state === 'Demonstração' => 'warning',
                        str_starts_with($state, 'Em teste') => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('lessons_opened')
                    ->label('Aulas abertas')
                    ->numeric()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('questions_answered')
                    ->label('Questões')
                    ->numeric()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('started_at')
                    ->label('Início')
                    ->dateTime('d/m/Y H:i', 'America/Sao_Paulo')
                    ->sortable(),
                TextColumn::make('expires_at')
                    ->label('Fim')
                    ->dateTime('d/m/Y H:i', 'America/Sao_Paulo')
                    ->sortable(),
                TextColumn::make('user.last_login_at')
                    ->label('Último login')
                    ->since()
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('situacao')
                    ->label('Situação')
                    ->options([
                        'active' => 'Em teste agora',
                        'expired' => 'Encerrado',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->where('expires_at', '>', now()),
                        'expired' => $query->where('expires_at', '<=', now()),
                        default => $query,
                    }),
                SelectFilter::make('course_id')
                    ->label('Curso')
                    ->relationship('course', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                Action::make('whatsapp')
                    ->label('WhatsApp')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->color('success')
                    ->url(fn (CourseTrial $record): ?string => Phone::whatsappUrl($record->user?->phone), shouldOpenInNewTab: true)
                    ->visible(fn (CourseTrial $record): bool => Phone::whatsappUrl($record->user?->phone) !== null),
                Action::make('student')
                    ->label('Ver aluno')
                    ->icon('heroicon-o-user')
                    ->url(fn (CourseTrial $record): ?string => $record->user ? UserResource::getUrl('edit', ['record' => $record->user]) : null)
                    ->visible(fn (CourseTrial $record): bool => $record->user !== null),
            ]);
    }
}
