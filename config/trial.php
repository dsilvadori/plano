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

    /*
    | Avisos para quem está no teste: a partir de quantos dias restantes o aviso de
    | "seu teste está acabando" aparece, e o checkout da assinatura Premium anual
    | oferecido junto com o checkout do curso (deixe vazio para não oferecer).
    */
    'ending_soon_days' => (int) env('TRIAL_ENDING_SOON_DAYS', 3),

    'premium_checkout_url' => env('TRIAL_PREMIUM_CHECKOUT_URL', 'https://pay.plataformatutory.com.br/checkout/cdec7a47-ba0d-4ee4-9fe2-6ea5e256f725'),

];
