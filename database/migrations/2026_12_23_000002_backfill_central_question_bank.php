<?php

use App\Services\Questions\QuestionIndexer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Classifica as questões existentes e resume o histórico de respostas de cada aluno.
     * Pode ser refeito a qualquer momento com `php artisan questions:reindex`.
     */
    public function up(): void
    {
        $indexer = app(QuestionIndexer::class);
        $indexer->reindexAll();
        $indexer->rebuildUserStates();
    }

    public function down(): void
    {
        // Dados calculados: somem com as colunas na migração anterior.
    }
};
