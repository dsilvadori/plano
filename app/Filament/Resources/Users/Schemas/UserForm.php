<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\Course;
use App\Models\StudentCourse;
use App\Models\User;
use App\Rules\Cpf;
use App\Support\Cpf as CpfHelper;
use App\Support\Phone;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->label('Nome')->required(),
                TextInput::make('email')->label('E-mail')->email()->required()->unique(ignoreRecord: true),
                TextInput::make('phone')
                    ->label('Telefone/WhatsApp')
                    ->helperText(fn (?User $record): ?string => Phone::whatsappUrl($record?->phone) ? 'Abrir conversa: '.Phone::whatsappUrl($record->phone) : null),
                Placeholder::make('trial_info')
                    ->label('Teste grátis')
                    ->visible(fn (?User $record): bool => (bool) $record?->courseTrial)
                    ->content(function (?User $record): string {
                        $trial = $record?->courseTrial;

                        if (! $trial) {
                            return '';
                        }

                        $tz = 'America/Sao_Paulo';
                        $status = $trial->isActive() ? 'Em andamento ('.$trial->daysLeft().' dia(s) restantes)' : 'Encerrado';

                        return sprintf(
                            '%s · Curso: %s · De %s até %s',
                            $status,
                            $trial->course?->name ?? 'curso removido',
                            $trial->started_at->timezone($tz)->format('d/m/Y H:i'),
                            $trial->expires_at->timezone($tz)->format('d/m/Y H:i'),
                        );
                    }),
                TextInput::make('cpf')
                    ->label('CPF')
                    ->mask('999.999.999-99')
                    ->rule(new Cpf)
                    ->rule(fn (?User $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record) {
                        $taken = User::query()
                            ->where('cpf', CpfHelper::normalize((string) $value))
                            ->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))
                            ->exists();

                        if ($taken) {
                            $fail('Este CPF já está cadastrado em outra conta.');
                        }
                    })
                    ->formatStateUsing(fn (?string $state): ?string => $state ? CpfHelper::format($state) : null)
                    ->dehydrateStateUsing(fn (?string $state): ?string => CpfHelper::normalize($state) ?: null),
                Select::make('role')
                    ->label('Perfil')
                    ->options([
                        'admin' => 'Administrador',
                        'student' => 'Aluno',
                        'subscriber' => 'Assinante',
                        'teacher' => 'Professor (painel de simulados)',
                    ])
                    ->live()
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                        if ($state === 'subscriber' && blank($get('access_expires_at'))) {
                            $set('access_expires_at', StudentCourse::defaultExpiration()->toDateTimeString());
                        }
                    })
                    ->required(),
                Toggle::make('trial_demo')
                    ->label('Conta de demonstração (teste grátis permanente)')
                    ->helperText('Para gravar vídeos: o teste grátis desta conta nunca vence e ela pode trocar de curso tocando em "Testar 7 dias grátis" em outro curso. Cada troca recomeça o teste (7 dias e limites do dia zerados). Não use em conta de aluno real.')
                    ->visible(fn (Get $get): bool => $get('role') === 'student'),
                DateTimePicker::make('access_expires_at')
                    ->label('Assinatura válida até')
                    ->native(false)
                    ->seconds(false)
                    ->displayFormat('d/m/Y H:i')
                    ->timezone('America/Sao_Paulo')
                    ->default(fn (): string => StudentCourse::defaultExpiration()->toDateTimeString())
                    ->visible(fn (Get $get): bool => $get('role') === 'subscriber')
                    ->helperText('Assinantes acessam todos os cursos ativos até esta data. Em branco = sem limite.'),
                TextInput::make('tutory_customer_id')->label('ID do cliente na Tutory'),
                Select::make('course_ids')
                    ->label('Cursos liberados')
                    ->multiple()
                    ->options(fn (): array => Course::query()
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Course $course): array => [
                            $course->id => $course->is_active
                                ? $course->name
                                : "{$course->name} (inativo/provisório)",
                        ])
                        ->all())
                    ->searchable()
                    ->preload()
                    ->dehydrated(false)
                    ->afterStateHydrated(function (Select $component, ?User $record): void {
                        if (! $record?->exists) {
                            return;
                        }

                        $component->state($record->courses()->pluck('courses.id')->map(fn ($id) => (string) $id)->all());
                    })
                    ->helperText('Opcional. Para alunos, libera o acesso manual aos cursos selecionados, com 1 ano de prazo. Ajuste os prazos na aba "Cursos do aluno" abaixo.'),
                TextInput::make('password')
                    ->label('Senha')
                    ->password()
                    ->dehydrated(fn ($state) => filled($state))
                    ->helperText('Opcional. Para alunos e assinantes, o sistema envia um e-mail de primeiro acesso para criarem a própria senha.'),
            ]);
    }
}
