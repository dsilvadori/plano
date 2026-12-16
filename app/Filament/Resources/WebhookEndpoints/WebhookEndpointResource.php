<?php

namespace App\Filament\Resources\WebhookEndpoints;

use App\Filament\Resources\WebhookEndpoints\Pages\CreateWebhookEndpoint;
use App\Filament\Resources\WebhookEndpoints\Pages\EditWebhookEndpoint;
use App\Filament\Resources\WebhookEndpoints\Pages\ListWebhookEndpoints;
use App\Models\WebhookEndpoint;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class WebhookEndpointResource extends Resource
{
    protected static ?string $model = WebhookEndpoint::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|\UnitEnum|null $navigationGroup = 'Operação';

    protected static ?string $navigationLabel = 'Integrações (webhooks)';

    protected static ?string $modelLabel = 'integração';

    protected static ?string $pluralModelLabel = 'Integrações (webhooks)';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Nome da plataforma')
                ->placeholder('Ex.: Greenn, Hotmart, Kiwify')
                ->required()
                ->maxLength(255)
                ->live(onBlur: true)
                ->afterStateUpdated(function (?string $state, Set $set, string $operation): void {
                    if ($operation === 'create') {
                        $set('driver', WebhookEndpoint::guessDriver($state));
                    }
                }),
            Select::make('driver')
                ->label('Formato dos dados')
                ->options(WebhookEndpoint::driverOptions())
                ->default('generic')
                ->required()
                ->native(false)
                ->helperText('Plataformas sem formato próprio usam o "Genérico": status (paid/refunded/abandoned_cart...), email, name, phone, product_name e sale_id.'),
            Toggle::make('is_active')
                ->label('Ativa')
                ->default(true),
            Placeholder::make('url')
                ->label('URL do webhook')
                ->content(fn (?WebhookEndpoint $record): HtmlString => new HtmlString(
                    '<code style="word-break: break-all; user-select: all;">'.e($record?->url()).'</code>'
                ))
                ->helperText('Cole esta URL na plataforma de vendas, marcando todos os eventos. Todos ficam no histórico e no CRM; só venda paga, assinatura paga e reembolso/chargeback alteram a matrícula.')
                ->visible(fn (?WebhookEndpoint $record): bool => $record !== null)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Plataforma')->searchable()->sortable(),
                TextColumn::make('driver')
                    ->label('Formato')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => WebhookEndpoint::DRIVERS[$state]['label'] ?? $state),
                TextColumn::make('token')
                    ->label('URL do webhook')
                    ->formatStateUsing(fn (WebhookEndpoint $record): string => $record->url())
                    ->copyable()
                    ->copyableState(fn (WebhookEndpoint $record): string => $record->url())
                    ->copyMessage('URL copiada')
                    ->wrap(),
                IconColumn::make('is_active')->label('Ativa')->boolean(),
                TextColumn::make('events_count')->label('Eventos')->counts('events'),
                TextColumn::make('last_received_at')
                    ->label('Último evento')
                    ->dateTime('d/m/Y H:i', 'America/Sao_Paulo')
                    ->placeholder('Nunca'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('regenerateToken')
                    ->label('Gerar nova URL')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('A URL atual para de funcionar na hora. Você precisará colar a nova URL na plataforma de vendas.')
                    ->action(function (WebhookEndpoint $record): void {
                        $record->regenerateToken();

                        Notification::make()->title('Nova URL gerada. Atualize-a na plataforma de vendas.')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebhookEndpoints::route('/'),
            'create' => CreateWebhookEndpoint::route('/create'),
            'edit' => EditWebhookEndpoint::route('/{record}/edit'),
        ];
    }
}
