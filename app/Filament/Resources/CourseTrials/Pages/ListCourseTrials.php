<?php

namespace App\Filament\Resources\CourseTrials\Pages;

use App\Filament\Resources\CourseTrials\CourseTrialResource;
use App\Models\CourseTrial;
use Filament\Resources\Pages\ListRecords;

class ListCourseTrials extends ListRecords
{
    protected static string $resource = CourseTrialResource::class;

    public function getSubheading(): ?string
    {
        $total = CourseTrial::query()->count();
        $active = CourseTrial::query()->active()->count();

        return sprintf('%d teste(s) no total · %d em andamento · %d encerrado(s)', $total, $active, $total - $active);
    }
}
