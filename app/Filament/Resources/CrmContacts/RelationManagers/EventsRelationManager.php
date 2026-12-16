<?php

namespace App\Filament\Resources\CrmContacts\RelationManagers;

use App\Filament\Resources\WebhookEvents\WebhookEventResource;
use App\Models\WebhookEvent;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    protected static ?string $title = 'Histórico de eventos';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Recebido em')->dateTime('d/m/Y H:i', 'America/Sao_Paulo'),
                TextColumn::make('provider')
                    ->label('Plataforma')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => str($state)->headline()->toString()),
                TextColumn::make('event_type')->label('Evento'),
                TextColumn::make('payload')
                    ->label('Produto')
                    ->state(fn (WebhookEvent $record): ?string => data_get($record->payload, 'product.name')
                        ?? data_get($record->payload, 'purchase.product_name')
                        ?? data_get($record->payload, 'produto.nome')
                        ?? data_get($record->payload, 'product_name'))
                    ->placeholder('-')
                    ->wrap(),
                TextColumn::make('error_message')->label('Resultado')->placeholder('-')->wrap()->limit(120),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Ver')
                    ->url(fn (WebhookEvent $record): string => WebhookEventResource::getUrl('edit', ['record' => $record])),
            ]);
    }
}
