<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Conta de demonstração (gravação de vídeos): teste grátis sem prazo e com troca de curso.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('trial_demo')->default(false)->after('cpf');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('trial_demo');
        });
    }
};
