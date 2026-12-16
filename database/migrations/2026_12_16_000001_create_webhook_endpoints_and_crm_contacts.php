<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('driver');
            $table->string('token', 64)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_received_at')->nullable();
            $table->timestamps();
        });

        Schema::create('crm_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('name')->nullable();
            $table->string('phone')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('last_status')->nullable()->index();
            $table->string('last_event_type')->nullable();
            $table->string('last_provider')->nullable();
            $table->string('last_product_name')->nullable();
            $table->timestamp('last_event_at')->nullable()->index();
            $table->string('follow_up_status')->default('new')->index();
            $table->timestamp('contacted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('webhook_events', function (Blueprint $table) {
            $table->foreignId('webhook_endpoint_id')->nullable()->after('provider')->constrained()->nullOnDelete();
            $table->foreignId('crm_contact_id')->nullable()->after('webhook_endpoint_id')->constrained()->nullOnDelete();
        });

        // Já deixa pronta a URL da Greenn; o admin copia em Operação > Integrações (webhooks).
        DB::table('webhook_endpoints')->insert([
            'name' => 'Greenn',
            'slug' => 'greenn',
            'driver' => 'greenn',
            'token' => Str::random(40),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('crm_contact_id');
            $table->dropConstrainedForeignId('webhook_endpoint_id');
        });

        Schema::dropIfExists('crm_contacts');
        Schema::dropIfExists('webhook_endpoints');
    }
};
