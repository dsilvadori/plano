<?php

namespace App\Services\Questions;

use App\Models\Question;
use App\Support\QuestionTaxonomy;
use Closure;

/** Campos opcionais da questão aceitos por todos os formatos de importação (XLSX, CSV e JSON). */
class QuestionImportFields
{
    protected const TEXT = [
        'exam_board' => ['banca_questao', 'question_exam_board'],
        'exam_name' => ['concurso_questao', 'question_exam_name'],
        'institution' => ['instituicao', 'orgao', 'institution'],
        'position' => ['cargo', 'position'],
        'education_level' => ['escolaridade', 'nivel', 'education_level'],
        'formation_area' => ['area_formacao', 'area_de_formacao', 'formation_area'],
        'practice_area' => ['area_atuacao', 'area_de_atuacao', 'practice_area'],
        'difficulty' => ['dificuldade', 'difficulty'],
        'support_text' => ['texto_apoio', 'texto_de_apoio', 'support_text'],
        'teacher_commentary' => ['comentario_professor', 'teacher_commentary'],
    ];

    protected const BOOLEAN = [
        'is_annulled' => ['anulada', 'is_annulled'],
        'is_outdated' => ['desatualizada', 'is_outdated'],
    ];

    /**
     * Só devolve o que veio preenchido, para uma reimportação não limpar o que foi classificado no admin.
     *
     * @param  Closure(array<int, string>): ?string  $value
     * @return array<string, mixed>
     */
    public static function extract(Closure $value): array
    {
        $fields = array_filter(array_map($value, self::TEXT), fn (?string $text) => filled($text));
        $year = $value(['ano_questao', 'question_exam_year']);

        if ($year !== null && preg_match('/^(19|20)\d{2}$/', $year)) {
            $fields['exam_year'] = (int) $year;
        }

        $origin = QuestionTaxonomy::key($value(['origem_questao', 'autoria', 'origin']));

        if ($origin !== '') {
            $fields['origin'] = in_array($origin, ['autoral', 'inedita', 'propria'], true) ? 'authored' : 'exam';
        }

        foreach (self::BOOLEAN as $field => $keys) {
            $flag = QuestionTaxonomy::key($value($keys));

            if ($flag !== '') {
                $fields[$field] = in_array($flag, ['1', 'sim', 's', 'true', 'x', 'verdadeiro'], true);
            }
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    public static function export(Question $question): array
    {
        $fields = [];

        foreach (self::TEXT as $field => $keys) {
            if ($field !== 'difficulty' && filled($question->{$field})) {
                $fields[$keys[0]] = $question->{$field};
            }
        }

        if ($question->exam_year) {
            $fields['ano_questao'] = (string) $question->exam_year;
        }

        if ($question->origin) {
            $fields['autoria'] = $question->origin === 'authored' ? 'autoral' : 'prova';
        }

        foreach (self::BOOLEAN as $field => $keys) {
            if ($question->{$field}) {
                $fields[$keys[0]] = 'sim';
            }
        }

        return $fields;
    }
}
