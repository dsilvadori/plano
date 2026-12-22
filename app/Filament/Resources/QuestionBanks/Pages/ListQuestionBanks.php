<?php

namespace App\Filament\Resources\QuestionBanks\Pages;

use App\Filament\Resources\QuestionBanks\QuestionBankResource;
use App\Services\QuestionJsonTransfer;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ListQuestionBanks extends ListRecords
{
    protected static string $resource = QuestionBankResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportJson')
                ->label('Exportar JSON')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (QuestionJsonTransfer $transfer): StreamedResponse => self::download($transfer->exportToJson())),
            Action::make('importJson')
                ->label('Importar JSON')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->modalHeading('Importar questões por JSON')
                ->modalDescription('Aceita o arquivo gerado por "Exportar JSON" ou uma lista de questões. Cadernos com o mesmo título e concurso são atualizados: questões com o mesmo número (ou enunciado) são atualizadas e as novas são acrescentadas. Nenhuma questão é apagada.')
                ->form([
                    FileUpload::make('file')
                        ->label('Arquivo JSON')
                        ->disk('local')
                        ->directory('imports/questions')
                        ->acceptedFileTypes(['application/json', 'text/plain', 'text/json'])
                        ->maxSize(51200)
                        ->required(),
                    Toggle::make('publish')
                        ->label('Publicar os cadernos importados')
                        ->helperText('Desligado: cadernos novos entram como rascunho para revisão e os existentes mantêm o status.'),
                ])
                ->action(function (array $data, QuestionJsonTransfer $transfer): void {
                    $path = Arr::first(Arr::wrap($data['file'] ?? null));
                    // Milhares de questões levam alguns segundos; evita cortar no meio do limite padrão.
                    @set_time_limit(300);

                    try {
                        $summary = $transfer->importFile(Storage::disk('local')->path((string) $path), (bool) ($data['publish'] ?? false));
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('Não foi possível importar o JSON.')
                            ->body($exception->getMessage())
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    } finally {
                        if (filled($path)) {
                            Storage::disk('local')->delete((string) $path);
                        }
                    }

                    $skipped = count($summary['skipped']);

                    Notification::make()
                        ->title('Questões importadas.')
                        ->body(new HtmlString(implode('<br>', array_map('e', array_filter([
                            "Cadernos: {$summary['banks_created']} novo(s), {$summary['banks_updated']} atualizado(s).",
                            "Questões: {$summary['questions_created']} nova(s), {$summary['questions_updated']} atualizada(s).",
                            $skipped > 0 ? "Ignoradas: {$skipped}. ".implode('; ', array_slice($summary['skipped'], 0, 5)).($skipped > 5 ? '…' : '') : null,
                        ])))))
                        ->color($skipped > 0 ? 'warning' : 'success')
                        ->icon($skipped > 0 ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-check-circle')
                        ->persistent()
                        ->send();
                }),
            CreateAction::make(),
        ];
    }

    public static function download(string $json): StreamedResponse
    {
        return response()->streamDownload(
            fn () => print($json),
            'questoes-'.now()->format('Y-m-d-His').'.json',
            ['Content-Type' => 'application/json; charset=UTF-8'],
        );
    }
}
