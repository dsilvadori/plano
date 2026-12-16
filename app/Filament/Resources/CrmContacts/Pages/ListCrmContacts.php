<?php

namespace App\Filament\Resources\CrmContacts\Pages;

use App\Filament\Resources\CrmContacts\CrmContactResource;
use App\Models\CrmContact;
use App\Support\CrmStatus;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCrmContacts extends ListRecords
{
    protected static string $resource = CrmContactResource::class;

    /** Atalhos para as filas de abordagem mais comuns. */
    public function getTabs(): array
    {
        $tab = fn (string $label, array $statuses): Tab => Tab::make($label)
            ->badge(CrmContact::whereIn('last_status', $statuses)->where('follow_up_status', 'new')->count() ?: null)
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('last_status', $statuses));

        return [
            'all' => Tab::make('Todos'),
            'abandoned' => $tab('Carrinho abandonado', [CrmStatus::ABANDONED_CART]),
            'pending' => $tab('Aguardando / recusado', [CrmStatus::WAITING_PAYMENT, CrmStatus::REFUSED]),
            'refunded' => $tab('Reembolso / chargeback', [CrmStatus::REFUNDED, CrmStatus::CHARGEBACK]),
            'subscription' => $tab('Assinatura em risco', [CrmStatus::SUBSCRIPTION_UNPAID, CrmStatus::SUBSCRIPTION_CANCELED, CrmStatus::TRIALING]),
            'customers' => Tab::make('Clientes')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('last_status', [CrmStatus::PAID, CrmStatus::SUBSCRIPTION_PAID])),
        ];
    }
}
