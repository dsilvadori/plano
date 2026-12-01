<?php

namespace App\Filament\Resources\CourseTrials;

use App\Filament\Resources\CourseTrials\Pages\ListCourseTrials;
use App\Filament\Resources\CourseTrials\Tables\CourseTrialsTable;
use App\Models\CourseTrial;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Área do admin só com os alunos que fizeram o teste grátis (somente leitura).
 */
class CourseTrialResource extends Resource
{
    protected static ?string $model = CourseTrial::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|\UnitEnum|null $navigationGroup = 'Operação';

    protected static ?string $navigationLabel = 'Testes grátis';

    protected static ?string $modelLabel = 'Teste grátis';

    protected static ?string $pluralModelLabel = 'Testes grátis';

    protected static ?string $slug = 'testes-gratis';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $active = CourseTrial::query()->active()->count();

        return $active > 0 ? (string) $active : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Alunos em teste agora';
    }

    public static function table(Table $table): Table
    {
        return CourseTrialsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCourseTrials::route('/'),
        ];
    }
}
