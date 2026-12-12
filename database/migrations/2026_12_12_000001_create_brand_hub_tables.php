<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TYTO Brand Hub : jetons d'envoi des maquettes (stockés hachés, révocables) et travaux de publication
 * vers le dépôt GitHub du Brand Hub (un travail par requête, rejouable grâce à la clé d'idempotence).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brand_hub_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->char('token_hash', 64)->unique();
            $table->boolean('can_publish')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('brand_hub_jobs', function (Blueprint $table) {
            $table->string('id', 40)->primary();
            $table->foreignId('brand_hub_token_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 128);
            $table->char('request_hash', 64);
            $table->string('kind', 10);
            $table->string('format', 20)->nullable();
            $table->boolean('dry_run')->default(false);
            $table->string('status', 20)->index();
            $table->json('payload');
            $table->json('result')->nullable();
            $table->json('errors')->nullable();
            $table->string('commit_sha', 40)->nullable();
            $table->string('deployment_status', 10)->nullable();
            $table->timestamp('deployment_checked_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['brand_hub_token_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brand_hub_jobs');
        Schema::dropIfExists('brand_hub_tokens');
    }
};
