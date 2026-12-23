<?php

namespace App\Filament\Resources\Simulations\Pages;

use App\Filament\Resources\Simulations\SimulationResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSimulation extends CreateRecord
{
    protected static string $resource = SimulationResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return array_merge($data, ['kind' => 'teacher', 'user_id' => auth()->id()]);
    }

    /** As questões são escolhidas na página do simulado. */
    protected function getRedirectUrl(): string
    {
        return SimulationResource::getUrl('edit', ['record' => $this->record]);
    }
}
