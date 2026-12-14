<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9c. The record of the PDFs the frontend produced (api-contract section 12). Metadata only: the PDFs are
 * generated on the frontend, so there is no stored file. One row per download, email or share, so a document can
 * appear several times.
 *
 * The subject and the matter, client and bill it belongs to are plain strings, not foreign keys, like the audit trail:
 * the record of what was produced outlives a deleted draft, and a malformed `filter[bill_id]` must never be a
 * database type error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();

            $table->string('type', 40);
            $table->string('subject_type', 20);
            $table->string('subject_id', 36);

            // Resolved by the server from the subject, so a matter's Documents tab includes its bills' documents.
            $table->string('matter_id', 36)->nullable();
            $table->string('client_id', 36)->nullable();
            $table->string('bill_id', 36)->nullable();

            $table->string('number', 40)->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->index(['firm_id', 'generated_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index('matter_id');
            $table->index('client_id');
            $table->index('bill_id');
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};