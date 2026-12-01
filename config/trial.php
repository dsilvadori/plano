<?php

return [

    /*
    | Limites diários do teste grátis (dia no horário de Brasília). Rever uma aula já
    | aberta ou refazer uma questão já respondida não conta de novo. Use 0 para não
    | limitar. Depois de mudar no .env, rode `php artisan config:cache`.
    */
    'lessons_per_day' => (int) env('TRIAL_LESSONS_PER_DAY', 3),

    'questions_per_day' => (int) env('TRIAL_QUESTIONS_PER_DAY', 20),

    'timezone' => 'America/Sao_Paulo',

];
