<?php

return [

    /*
    | Exibir a banca (exam_board) para o aluno no banco de questões: no cartão do
    | caderno, no filtro "Banca" e na busca. Desligado por enquanto; para voltar a
    | exibir, defina QUESTIONS_SHOW_EXAM_BOARD=true no .env e rode
    | `php artisan config:cache`. O cadastro da banca no admin não é afetado.
    */
    'show_exam_board' => (bool) env('QUESTIONS_SHOW_EXAM_BOARD', false),

];
