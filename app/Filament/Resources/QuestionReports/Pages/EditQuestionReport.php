<?php

namespace App\Filament\Resources\QuestionReports\Pages;

use App\Filament\Resources\QuestionReports\QuestionReportResource;
use Filament\Resources\Pages\EditRecord;

class EditQuestionReport extends EditRecord
{
    protected static string $resource = QuestionReportResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $open = $data['status'] === 'open';

        return $data + [
            'resolved_by' => $open ? null : auth()->id(),
            'resolved_at' => $open ? null : now(),
        ];
    }
}
