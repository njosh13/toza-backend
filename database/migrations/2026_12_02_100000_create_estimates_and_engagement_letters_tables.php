<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per firm, per kind, per year: EST-2026-0001, ENG-2026-0001 (api-contract section 12).
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last')->default(0);
            $table->timestamps();

            $table->unique(['firm_id', 'kind', 'year']);
        });

        Schema::create('estimates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->string('number', 40);
            $table->unsignedInteger('version')->default(1);
            $table->foreignUuid('supersedes_id')->nullable()->constrained('estimates')->nullOnDelete();

            // Exactly one of client_id or prospect.
            $table->foreignUuid('client_id')->nullable()->constrained('clients')->restrictOnDelete();
            $table->json('prospect')->nullable();
            $table->string('prospect_name')->nullable();
            $table->foreignUuid('matter_id')->nullable()->constrained('matters')->restrictOnDelete();

            $table->string('matter_type', 40);
            $table->unsignedTinyInteger('schedule');
            $table->string('basis', 30);
            $table->date('matter_date');
            $table->json('inputs');
            $table->json('adjustments');
            $table->json('add_ons');
            $table->json('hourly')->nullable();
            $table->bigInteger('negotiated_fee_cents')->nullable();
            $table->json('litigation')->nullable();
            $table->json('flow')->nullable();

            // The engine's answer when last saved. Saved estimates are never recalculated.
            $table->json('result_snapshot');
            $table->bigInteger('total_cents');
            $table->bigInteger('fee_cents');
            $table->bigInteger('minimum_cents');
            $table->foreignUuid('order_version_id')->constrained('aro_versions');

            $table->string('status', 20)->default('draft');
            $table->date('sent_on')->nullable();
            $table->date('valid_until')->nullable();
            $table->date('accepted_on')->nullable();
            $table->date('declined_on')->nullable();
            $table->text('decline_reason')->nullable();
            $table->text('notes')->nullable();
            $table->text('floor_override_reason')->nullable();
            $table->string('floor_overridden_by_name')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // A revision keeps the number and raises the version. A deleted draft keeps its number reserved.
            $table->unique(['firm_id', 'number', 'version']);
            $table->index(['firm_id', 'status']);
            $table->index(['firm_id', 'matter_id']);
            $table->index(['firm_id', 'created_by']);
        });

        Schema::create('engagement_letters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->string('number', 40);
            $table->foreignUuid('matter_id')->constrained('matters')->restrictOnDelete();
            $table->foreignUuid('estimate_id')->nullable()->constrained('estimates')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->text('scope');
            $table->date('issued_on')->nullable();
            $table->date('signed_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['firm_id', 'number']);
            $table->index(['firm_id', 'matter_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_letters');
        Schema::dropIfExists('estimates');
        Schema::dropIfExists('document_sequences');
    }
};
