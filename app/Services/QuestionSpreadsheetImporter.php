<?php

namespace App\Services;

use App\Models\QuestionBank;
use App\Models\QuestionImportBatch;
use App\Services\Questions\QuestionBankReplacer;
use App\Services\Questions\QuestionImportFields;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class QuestionSpreadsheetImporter
{
    /**
     * Alternativas fixas das questões Certo/Errado (Cebraspe, Quadrix etc.).
     */
    protected const TRUE_FALSE_OPTIONS = [
        ['label' => 'c', 'text' => 'Certo'],
        ['label' => 'e', 'text' => 'Errado'],
    ];

    public function import(QuestionBank $bank, string $path, ?int $userId = null): QuestionImportBatch
    {
        return $this->importParsedQuestions($bank, $this->parse($path), $userId, 'xlsx', $bank->source_file_path);
    }

    public function importParsedQuestions(QuestionBank $bank, array $parsedQuestions, ?int $userId = null, string $sourceType = 'xlsx', ?string $filePath = null): QuestionImportBatch
    {
        $batch = QuestionImportBatch::query()->create([
            'course_id' => null,
            'question_bank_id' => $bank->id,
            'created_by' => $userId,
            'source_type' => $sourceType,
            'file_path' => $filePath,
            'status' => 'extracting',
        ]);

        DB::transaction(function () use ($bank, $batch, $parsedQuestions): void {
            $removedQuestions = app(QuestionBankReplacer::class)->replace($bank, array_map(fn (array $parsedQuestion): array => [
                'attributes' => [
                    'number' => $parsedQuestion['number'],
                    'subject' => $parsedQuestion['subject'],
                    'topic' => $parsedQuestion['topic'],
                    'subtopic' => $parsedQuestion['subtopic'],
                    'statement' => $parsedQuestion['statement'],
                    'type' => $parsedQuestion['type'] ?? 'multiple_choice',
                    'answer_key' => $parsedQuestion['answer_key'],
                    'commentary' => $parsedQuestion['commentary'],
                    'commentary_provider' => filled($parsedQuestion['commentary']) ? $batch->source_type : null,
                    'source_reference' => $parsedQuestion['source_reference'],
                    'status' => $parsedQuestion['answer_key'] ? 'published' : 'review',
                    'metadata' => [
                        'import_batch_id' => $batch->id,
                        'observacoes_revisao' => $parsedQuestion['review_notes'],
                        'image_urls' => $parsedQuestion['image_urls'] ?? [],
                        'image_description' => $parsedQuestion['image_description'] ?? null,
                    ],
                    ...($parsedQuestion['extra'] ?? []),
                ],
                'options' => ($parsedQuestion['type'] ?? 'multiple_choice') === 'true_false'
                    ? self::TRUE_FALSE_OPTIONS
                    : $this->normalizeOptions($parsedQuestion['options']),
            ], $parsedQuestions));

            $batch->forceFill([
                'status' => 'imported',
                'questions_found' => count($parsedQuestions),
                'questions_imported' => count($parsedQuestions),
                'summary' => [
                    'source' => $batch->source_type,
                    'removed_questions' => $removedQuestions,
                    'without_answer_key' => collect($parsedQuestions)->whereNull('answer_key')->count(),
                    'imported_numbers' => collect($parsedQuestions)->pluck('number')->all(),
                ],
            ])->save();

            $bank->forceFill([
                'course_id' => null,
                'source_type' => $batch->source_type,
                'status' => collect($parsedQuestions)->contains(fn (array $question): bool => filled($question['answer_key'])) ? 'published' : 'draft',
                'metadata' => array_replace($bank->metadata ?? [], [
                    'last_import_batch_id' => $batch->id,
                    'last_imported_at' => now()->toIso8601String(),
                    'questions_imported' => count($parsedQuestions),
                    'last_import_source' => $batch->source_type,
                ]),
            ])->save();
        });

        return $batch->fresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function parse(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Planilha não encontrada: {$path}");
        }

        if (Str::lower(pathinfo($path, PATHINFO_EXTENSION)) === 'csv') {
            return $this->finishParsing($this->parseRows($this->readCsvRows($path)));
        }

        $archive = new ZipArchive();

        if ($archive->open($path) !== true) {
            throw new RuntimeException("Não foi possível abrir a planilha: {$path}");
        }

        try {
            $sharedStrings = $this->readSharedStrings($archive);
            $sheets = $this->readSheets($archive);
            $questions = [];

            foreach ($sheets as $sheet) {
                $rows = $this->readWorksheetRows($archive, $sheet['target'], $sharedStrings);
                $questions = array_merge($questions, $this->parseRows($rows));
            }
        } finally {
            $archive->close();
        }

        return $this->finishParsing($questions);
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<int, array<string, mixed>>
     */
    protected function finishParsing(array $questions): array
    {
        $questions = collect($questions)
            ->unique('number')
            ->sortBy('number')
            ->values()
            ->all();

        if ($questions === []) {
            throw new RuntimeException('A planilha não possui questões importáveis. Confira as colunas numero e enunciado, e preencha as alternativas (múltipla escolha) ou o gabarito CERTO/ERRADO (Certo/Errado).');
        }

        return $questions;
    }

    /**
     * CSV exportado do Excel ou do Google Planilhas: separador e codificação detectados pelo conteúdo.
     *
     * @return array<int, array<int, string>>
     */
    protected function readCsvRows(string $path): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path));

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }

        $header = strtok($contents, "\n") ?: '';
        $separator = collect([';', ',', "\t"])->sortByDesc(fn (string $candidate) => substr_count($header, $candidate))->first();
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);
        $rows = [];

        while (($row = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $rows[] = array_map(fn ($value): string => (string) $value, $row);
        }

        fclose($stream);

        return $rows;
    }

    /**
     * @param  array<int, array{label: string, text: string}>  $options
     * @return array<int, array{label: string, text: string}>
     */
    protected function normalizeOptions(array $options): array
    {
        $availableLabels = ['a', 'b', 'c', 'd', 'e'];
        $usedLabels = [];

        return collect($options)
            ->map(function (array $option) use ($availableLabels, &$usedLabels): ?array {
                $text = trim((string) ($option['text'] ?? ''));

                if ($text === '') {
                    return null;
                }

                $label = Str::of((string) ($option['label'] ?? ''))->lower()->ascii()->value();

                if (! in_array($label, $availableLabels, true) || in_array($label, $usedLabels, true)) {
                    $label = collect($availableLabels)
                        ->first(fn (string $candidate): bool => ! in_array($candidate, $usedLabels, true));
                }

                if (! is_string($label)) {
                    return null;
                }

                $usedLabels[] = $label;

                return [
                    'label' => $label,
                    'text' => $text,
                    'commentary' => $option['commentary'] ?? null,
                ];
            })
            ->filter()
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function parseRows(array $rows): array
    {
        $headers = null;
        $questions = [];

        foreach ($rows as $row) {
            if ($headers === null) {
                $candidate = $this->headerColumns($row);

                if ($candidate !== null) {
                    $headers = $candidate;
                }

                continue;
            }

            $mapped = $this->mapRow($row, $headers);

            if ($mapped === null) {
                continue;
            }

            $questions[] = $mapped;
        }

        return $questions;
    }

    protected function headerColumns(array $row): ?array
    {
        $headers = collect($row)
            ->mapWithKeys(fn (string $value, string|int $column): array => [$this->normalizeHeader($value) => $column])
            ->filter(fn (string|int $column, string $header): bool => $header !== '')
            ->all();

        if (! isset($headers['numero'], $headers['enunciado'])) {
            return null;
        }

        return $headers;
    }

    protected function mapRow(array $row, array $headers): ?array
    {
        $number = (int) $this->cell($row, $headers, ['numero', 'n', 'questao', 'questao numero']);
        $statement = $this->cell($row, $headers, ['enunciado', 'pergunta', 'statement']);

        if ($number <= 0 || blank($statement)) {
            return null;
        }

        $options = collect(['a', 'b', 'c', 'd', 'e'])
            ->map(function (string $label) use ($row, $headers): ?array {
                $text = $this->cell($row, $headers, ["alternativa {$label}", "alternativa_{$label}", $label]);

                if (blank($text)) {
                    return null;
                }

                return [
                    'label' => $label,
                    'text' => $text,
                    'commentary' => $this->cell($row, $headers, ["comentario alternativa {$label}", "comentario {$label}"]),
                ];
            })
            ->filter()
            ->values()
            ->all();

        $rawAnswerKey = $this->cell($row, $headers, ['gabarito', 'resposta', 'answer_key']);
        $type = $this->questionType($this->cell($row, $headers, ['tipo', 'formato', 'type']), $options, $rawAnswerKey);

        if ($type === null) {
            return null;
        }

        return [
            'number' => $number,
            'type' => $type,
            'subject' => $this->cell($row, $headers, ['disciplina', 'materia']),
            'topic' => $this->cell($row, $headers, ['assunto', 'topico']),
            'subtopic' => $this->cell($row, $headers, ['subassunto', 'subtopico']),
            'statement' => $statement,
            'options' => $type === 'true_false' ? [] : $options,
            'answer_key' => $type === 'true_false'
                ? $this->normalizeTrueFalseAnswerKey($rawAnswerKey)
                : $this->normalizeAnswerKey($rawAnswerKey),
            'commentary' => $this->cell($row, $headers, ['comentario', 'comentario explicativo', 'explicacao']),
            'source_reference' => $this->cell($row, $headers, ['referencia origem', 'referencia_origem', 'origem']),
            'review_notes' => $this->cell($row, $headers, ['observacoes revisao', 'observacoes_revisao', 'observacoes']),
            'image_urls' => $this->imageUrlsFromRow($row, $headers),
            'image_description' => $this->cell($row, $headers, ['imagem descricao', 'imagem_descricao', 'descricao imagem', 'descricao_imagem']),
            'extra' => QuestionImportFields::extract(fn (array $keys): ?string => $this->cell($row, $headers, $keys)),
        ];
    }

    protected function imageUrlsFromRow(array $row, array $headers): array
    {
        $values = [
            $this->cell($row, $headers, ['imagem', 'imagem url', 'imagem_url', 'image', 'image url', 'image_url']),
            $this->cell($row, $headers, ['imagem enunciado', 'imagem_enunciado', 'statement image', 'statement_image']),
            $this->cell($row, $headers, ['imagem 1', 'imagem_1', 'image 1', 'image_1']),
            $this->cell($row, $headers, ['imagem 2', 'imagem_2', 'image 2', 'image_2']),
            $this->cell($row, $headers, ['imagem 3', 'imagem_3', 'image 3', 'image_3']),
        ];

        return collect($values)
            ->filter()
            ->flatMap(fn (string $value): array => preg_split('/[\n;,|]+/', $value) ?: [])
            ->map(fn (string $value): ?string => $this->normalizeImageUrl($value))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected function normalizeImageUrl(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (Str::startsWith($value, ['http://', 'https://', '//', '/'])) {
            return $value;
        }

        if (Str::startsWith($value, 'storage/')) {
            return '/'.$value;
        }

        return '/storage/'.ltrim($value, '/');
    }

    protected function cell(array $row, array $headers, array $keys): ?string
    {
        foreach ($keys as $key) {
            $column = $headers[$this->normalizeHeader($key)] ?? null;

            if ($column !== null) {
                $value = trim((string) Arr::get($row, $column, ''));

                return $value !== '' ? $value : null;
            }
        }

        return null;
    }

    protected function normalizeAnswerKey(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        $normalized = Str::of($value)->trim()->lower()->ascii()->value();

        return in_array($normalized, ['a', 'b', 'c', 'd', 'e'], true) ? $normalized : null;
    }

    /**
     * Decide o tipo da questão. A coluna "tipo" é opcional: sem ela, uma linha
     * sem alternativas e com gabarito CERTO/ERRADO é tratada como Certo/Errado.
     */
    protected function questionType(?string $declaredType, array $options, ?string $rawAnswerKey): ?string
    {
        $declared = Str::of((string) $declaredType)->lower()->ascii()->replaceMatches('/[^a-z]+/', ' ')->squish()->value();

        if (in_array($declared, ['certo errado', 'c e', 'ce', 'true false', 'verdadeiro falso', 'v f', 'vf'], true)) {
            return 'true_false';
        }

        if ($options !== []) {
            return 'multiple_choice';
        }

        if ($declared === '' && $this->normalizeTrueFalseAnswerKey($rawAnswerKey) !== null) {
            return 'true_false';
        }

        return null;
    }

    protected function normalizeTrueFalseAnswerKey(?string $value): ?string
    {
        $normalized = Str::of((string) $value)->trim()->lower()->ascii()->replaceMatches('/[^a-z]/', '')->value();

        return match ($normalized) {
            'certo', 'c', 'verdadeiro', 'v' => 'certo',
            'errado', 'e', 'falso', 'f' => 'errado',
            default => null,
        };
    }

    protected function normalizeHeader(string $value): string
    {
        return Str::of($value)
            ->trim()
            ->lower()
            ->ascii()
            ->replace(['-', '.'], ' ')
            ->replace('_', ' ')
            ->squish()
            ->value();
    }

    protected function readSheets(ZipArchive $archive): array
    {
        $workbook = $this->readXml($archive, 'xl/workbook.xml');
        $relationships = $this->readXml($archive, 'xl/_rels/workbook.xml.rels');
        $targetById = collect($relationships->xpath('//*[local-name()="Relationship"]') ?: [])
            ->mapWithKeys(fn (\SimpleXMLElement $relationship): array => [
                (string) $relationship['Id'] => $this->normalizeWorkbookRelationshipTarget((string) $relationship['Target']),
            ]);

        return collect($workbook->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]') ?: [])
            ->map(function (\SimpleXMLElement $sheet) use ($targetById): array {
                $attributes = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $relationId = (string) $attributes['id'];

                return [
                    'name' => (string) $sheet['name'],
                    'target' => $targetById[$relationId],
                ];
            })
            ->all();
    }

    protected function normalizeWorkbookRelationshipTarget(string $target): string
    {
        $target = ltrim($target, '/');

        return Str::startsWith($target, 'xl/')
            ? $target
            : 'xl/' . $target;
    }

    protected function readSharedStrings(ZipArchive $archive): array
    {
        if ($archive->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $nodes = $this->readXml($archive, 'xl/sharedStrings.xml')->xpath('//*[local-name()="si"]') ?: [];

        return collect($nodes)
            ->map(function (\SimpleXMLElement $node): string {
                $texts = $node->xpath('.//*[local-name()="t"]') ?: [];

                return collect($texts)->map(fn (\SimpleXMLElement $text): string => (string) $text)->implode('');
            })
            ->all();
    }

    protected function readWorksheetRows(ZipArchive $archive, string $worksheetPath, array $sharedStrings): array
    {
        $rows = $this->readXml($archive, $worksheetPath)->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [];

        return collect($rows)->map(function (\SimpleXMLElement $row) use ($sharedStrings): array {
            $values = [];
            $cells = $row->xpath('./*[local-name()="c"]') ?: [];

            foreach ($cells as $cell) {
                $reference = (string) $cell['r'];
                $column = preg_replace('/\d+/', '', $reference) ?: $reference;
                $values[$column] = $this->readCellValue($cell, $sharedStrings);
            }

            return $values;
        })->all();
    }

    protected function readCellValue(\SimpleXMLElement $cell, array $sharedStrings): string
    {
        $type = (string) $cell['t'];

        if ($type === 's') {
            return (string) ($sharedStrings[(int) ($this->cellRawValue($cell) ?? 0)] ?? '');
        }

        if ($type === 'inlineStr') {
            $texts = $cell->xpath('.//*[local-name()="t"]') ?: [];

            return collect($texts)->map(fn (\SimpleXMLElement $text): string => (string) $text)->implode('');
        }

        return $this->cellRawValue($cell) ?? '';
    }

    protected function cellRawValue(\SimpleXMLElement $cell): ?string
    {
        $values = $cell->xpath('./*[local-name()="v"]') ?: [];

        if ($values === []) {
            return null;
        }

        return (string) $values[0];
    }

    protected function readXml(ZipArchive $archive, string $path): \SimpleXMLElement
    {
        $contents = $archive->getFromName($path);

        if ($contents === false) {
            throw new RuntimeException("XML da planilha não encontrado: {$path}");
        }

        $xml = simplexml_load_string($contents);

        if ($xml === false) {
            throw new RuntimeException("XML inválido na planilha: {$path}");
        }

        return $xml;
    }
}
