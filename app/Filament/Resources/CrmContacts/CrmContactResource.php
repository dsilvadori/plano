<?php

namespace App\Filament\Resources\CrmContacts;

use App\Filament\Resources\CrmContacts\Pages\EditCrmContact;
use App\Filament\Resources\CrmContacts\Pages\ListCrmContacts;
use App\Filament\Resources\CrmContacts\RelationManagers\EventsRelationManager;
use App\Models\CrmContact;
use App\Support\CrmStatus;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class CrmContactResource extends Resource
{
    protected static ?string $model = CrmContact::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|\UnitEnum|null $navigationGroup = 'CRM';

    protected static ?string $navigationLabel = 'Contatos';

    protected static ?string $modelLabel = 'contato';

    protected static ?string $pluralModelLabel = 'Contatos (CRM)';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = CrmContact::where('follow_up_status', 'new')
            ->whereNotIn('last_status', [CrmStatus::PAID, CrmStatus::SUBSCRIPTION_PAID, CrmStatus::OTHER])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Contatos novos para abordar';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nome')->maxLength(255),
            TextInput::make('email')->label('E-mail')->disabled(),
            TextInput::make('phone')->label('Telefone')->maxLength(30),
            Placeholder::make('last_status_info')
                ->label('Situação mais recente')
                ->content(fn (?CrmContact $record): string => $record
                    ? trim($record->statusLabel().' · '.($record->last_product_name ?: '-').' · '
                        .($record->last_event_at?->timezone('America/Sao_Paulo')->format('d/m/Y H:i') ?? ''), ' ·')
                    : '-'),
            Select::make('follow_up_status')
                ->label('Acompanhamento')
                ->options(CrmStatus::followUpOptions())
                ->required()
                ->native(false),
            Textarea::make('notes')
                ->label('Anotações')
                ->rows(5)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('last_event_at', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable()
                    ->description(fn (CrmContact $record): string => $record->email),
                TextColumn::make('email')->label('E-mail')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')->label('Telefone')->searchable()->placeholder('-'),
                TextColumn::make('last_status')
                    ->label('Situação')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => CrmStatus::label($state))
                    ->color(fn (?string $state): string => CrmStatus::color($state)),
                TextColumn::make('last_product_name')->label('Produto')->wrap()->limit(60)->placeholder('-'),
                TextColumn::make('last_provider')
                    ->label('Plataforma')
                    ->formatStateUsing(fn (?string $state): string => str((string) $state)->headline()->toString())
                    ->toggleable(),
                TextColumn::make('user_id')
                    ->label('Aluno?')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'Sim' : 'Não')
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->default(0)
                    ->toggleable(),
                TextColumn::make('follow_up_status')
                    ->label('Acompanhamento')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => CrmStatus::followUpOptions()[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        'new' => 'warning',
                        'contacted' => 'info',
                        'converted' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('last_event_at')->label('Último evento')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->sortable(),
                TextColumn::make('contacted_at')
                    ->label('Contatado em')
                    ->dateTime('d/m/Y H:i', 'America/Sao_Paulo')
                    ->placeholder('-')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('last_status')
                    ->label('Situação')
                    ->options(CrmStatus::options())
                    ->multiple(),
                SelectFilter::make('follow_up_status')
                    ->label('Acompanhamento')
                    ->options(CrmStatus::followUpOptions())
                    ->multiple(),
                SelectFilter::make('last_provider')
                    ->label('Plataforma')
                    ->options(fn (): array => CrmContact::query()->whereNotNull('last_provider')->distinct()
                        ->pluck('last_provider', 'last_provider')
                        ->map(fn (string $provider): string => str($provider)->headline()->toString())
                        ->all()),
                TernaryFilter::make('is_student')
                    ->label('Já é aluno?')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('user_id'),
                        false: fn (Builder $query) => $query->whereNull('user_id'),
                    ),
            ])
            ->recordActions([
                Action::make('whatsapp')
                    ->label('WhatsApp')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->color('success')
                    ->url(fn (CrmContact $record): ?string => $record->whatsappUrl(), shouldOpenInNewTab: true)
                    ->visible(fn (CrmContact $record): bool => $record->whatsappUrl() !== null),
                Action::make('email')
                    ->label('E-mail')
                    ->icon('heroicon-o-envelope')
                    ->color('gray')
                    ->url(fn (CrmContact $record): string => 'mailto:'.$record->email, shouldOpenInNewTab: true),
                Action::make('markContacted')
                    ->label('Contatado')
                    ->icon('heroicon-o-check')
                    ->color('info')
                    ->visible(fn (CrmContact $record): bool => $record->follow_up_status === 'new')
                    ->action(function (CrmContact $record): void {
                        $record->update(['follow_up_status' => 'contacted', 'contacted_at' => now()]);

                        Notification::make()->title('Contato marcado como contatado.')->success()->send();
                    }),
                EditAction::make()->label('Detalhes'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('markContacted')
                        ->label('Marcar como contatados')
                        ->icon('heroicon-o-check')
                        ->action(fn (Collection $records) => $records->each->update([
                            'follow_up_status' => 'contacted',
                            'contacted_at' => now(),
                        ]))
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCrmContacts::route('/'),
            'edit' => EditCrmContact::route('/{record}/edit'),
        ];
    }
}
