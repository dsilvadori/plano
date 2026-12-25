<?php

namespace App\Filament\Resources\Users\Tables;

use App\Models\Course;
use App\Models\User;
use App\Services\ManualStudentCourseLinker;
use App\Services\UserImpersonation;
use App\Support\Cpf;
use App\Support\Phone;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('courseTrial.course'))
            ->columns([
                TextColumn::make('name')->label('Nome')->searchable()->sortable(),
                TextColumn::make('email')->label('E-mail')->searchable(),
                TextColumn::make('cpf')
                    ->label('CPF')
                    ->formatStateUsing(fn (?string $state): string => Cpf::format($state))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('role')
                    ->label('Perfil')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'admin' => 'Administrador',
                        'student' => 'Aluno',
                        'subscriber' => 'Assinante',
                        'teacher' => 'Professor',
                        default => $state,
                    }),
                TextColumn::make('phone')
                    ->label('Telefone/WhatsApp')
                    ->formatStateUsing(fn (?string $state): string => Phone::format($state))
                    ->url(fn (User $record): ?string => Phone::whatsappUrl($record->phone), shouldOpenInNewTab: true)
                    ->color('success')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('trial_status')
                    ->label('Teste grátis')
                    ->badge()
                    ->state(fn (User $record): ?string => match (true) {
                        ! $record->courseTrial => null,
                        $record->courseTrial->isActive() => 'Em teste · '.$record->courseTrial->daysLeft().' dia(s)',
                        default => 'Teste encerrado',
                    })
                    ->color(fn (User $record): string => $record->courseTrial?->isActive() ? 'info' : 'gray')
                    ->description(fn (User $record): ?string => $record->courseTrial?->course?->name)
                    ->toggleable(),
                TextColumn::make('courses.name')->label('Curso')->badge()->separator(', '),
                TextColumn::make('last_login_at')->label('Último login')->since()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('trial')
                    ->label('Teste grátis')
                    ->options([
                        'active' => 'Em teste agora',
                        'expired' => 'Teste encerrado',
                        'any' => 'Já fez teste',
                        'none' => 'Nunca fez teste',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->whereHas('courseTrial', fn (Builder $q) => $q->where('expires_at', '>', now())),
                        'expired' => $query->whereHas('courseTrial', fn (Builder $q) => $q->where('expires_at', '<=', now())),
                        'any' => $query->whereHas('courseTrial'),
                        'none' => $query->whereDoesntHave('courseTrial'),
                        default => $query,
                    }),
                SelectFilter::make('role')
                    ->options([
                        'admin' => 'Admin',
                        'student' => 'Aluno',
                        'subscriber' => 'Assinante',
                        'teacher' => 'Professor',
                    ]),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('impersonate')
                    ->label('Entrar como usuário')
                    ->icon('heroicon-o-user-circle')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Entrar como este usuário?')
                    ->modalDescription('Você será levado para a área do aluno usando esta conta. Uma faixa ficará disponível para voltar ao admin.')
                    ->visible(fn ($record) => ! $record->is(auth()->user()))
                    ->action(function ($record, Request $request, UserImpersonation $impersonation) {
                        $impersonation->start($request, $record);

                        return redirect()
                            ->route('dashboard')
                            ->with('status', "Você está visualizando o sistema como {$record->name}.");
                    }),
                Action::make('linkCourses')
                    ->label('Vincular curso')
                    ->icon('heroicon-o-link')
                    ->visible(fn ($record) => $record->isStudent())
                    ->modalHeading('Vincular curso ao aluno')
                    ->modalDescription('Use esta ação quando o webhook falhar e você precisar liberar manualmente um ou mais cursos para o aluno.')
                    ->form([
                        Select::make('course_ids')
                            ->label('Cursos')
                            ->options(Course::query()->orderBy('name')->pluck('name', 'id'))
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->required(),
                    ])
                    ->action(function ($record, array $data, ManualStudentCourseLinker $linker) {
                        $linker->link($record, $data['course_ids'] ?? []);

                        Notification::make()
                            ->title('Cursos vinculados com sucesso.')
                            ->success()
                            ->send();
                    }),
                Action::make('sendReset')
                    ->label('Reenviar acesso')
                    ->color('gray')
                    ->action(function ($record) {
                        $token = Password::broker('first_access')->createToken($record);
                        $record->sendSetPasswordNotification($token);

                        Notification::make()->title('E-mail de criação de senha reenviado.')->success()->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
