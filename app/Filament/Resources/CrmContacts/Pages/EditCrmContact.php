<?php

namespace App\Filament\Resources\CrmContacts\Pages;

use App\Filament\Resources\CrmContacts\CrmContactResource;
use App\Models\CrmContact;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

class EditCrmContact extends EditRecord
{
    protected static string $resource = CrmContactResource::class;

    protected function getHeaderActions(): array
    {
        return [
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
        ];
    }

    /** Ao mudar para "contatado", registra quando. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (($data['follow_up_status'] ?? null) === 'contacted' && $this->getRecord()->follow_up_status !== 'contacted') {
            $data['contacted_at'] = now();
        }

        return $data;
    }
}
