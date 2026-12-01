<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Teste grátis fica separado de student_courses para que uma compra posterior
        // (webhook, planilha, admin) nunca herde o prazo curto do teste.
        Schema::create('course_trials', function (Blueprint $table) {
            $table->id();
            // Um teste por conta, em qualquer curso. Se a conta for apagada o registro
            // continua (sem user_id), para o CPF não ganhar outro teste.
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            // Um teste por CPF (só dígitos), mesmo criando outra conta.
            $table->char('cpf', 11)->unique();
            // Se o curso for apagado o registro continua, para o aluno não ganhar outro teste.
            $table->foreignId('course_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->boolean('allows_trial')->default(true)->after('is_featured');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->char('cpf', 11)->nullable()->unique()->after('phone');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'cpf')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique(['cpf']);
                $table->dropColumn('cpf');
            });
        }

        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('allows_trial');
        });

        Schema::dropIfExists('course_trials');
    }
};
