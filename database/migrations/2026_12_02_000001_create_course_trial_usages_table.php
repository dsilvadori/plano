<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Aulas abertas e questões respondidas durante o teste grátis, para os limites diários.
        Schema::create('course_trial_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_trial_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20); // lesson | question
            $table->unsignedBigInteger('item_id');
            $table->date('used_on');
            $table->timestamps();

            $table->unique(['course_trial_id', 'kind', 'item_id']);
            $table->index(['course_trial_id', 'kind', 'used_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_trial_usages');
    }
};
