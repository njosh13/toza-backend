<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Taxation of a disputed bill (api-contract section 11.2): one case per bill, its items (copied from the bill's saved
 * calculation), the Rule 11 objection windows, voucher files and the Rule 62A / 68A certificates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bill_id')->unique()->constrained('bills')->restrictOnDelete();
            $table->foreignUuid('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignUuid('matter_id')->constrained('matters')->restrictOnDelete();

            $table->string('status', 20)->default('open'); // open | decided
            $table->date('applied_for_on');
            $table->date('costs_order_on')->nullable();
            $table->string('taxing_officer')->nullable();
            $table->date('decision_on')->nullable();
            $table->date('reasons_received_on')->nullable();
            $table->bigInteger('costs_of_taxation_cents')->nullable();
            $table->text('notes')->nullable();

            // The sums, kept up to date by the workflow, so that lists can sort on them. The API works them out afresh.
            $table->bigInteger('claimed_total_cents')->default(0);
            $table->bigInteger('allowed_total_cents')->default(0);
            $table->unsignedInteger('disallowed_share')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['firm_id', 'status']);
        });

        Schema::create('taxation_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('taxation_id')->constrained('taxations')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('kind', 20); // fee | disbursement
            $table->string('line_kind', 40)->nullable();
            $table->text('description');
            $table->string('basis', 30)->nullable();
            $table->jsonb('rule_references');
            $table->unsignedInteger('folios')->nullable();
            $table->bigInteger('claimed_cents');
            $table->bigInteger('taxed_off_cents')->default(0);
            $table->text('reason')->nullable();
            $table->date('item_date')->nullable();
            $table->timestamps();

            $table->unique(['taxation_id', 'position']);
        });

        Schema::create('taxation_objections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('taxation_id')->constrained('taxations')->cascadeOnDelete();
            $table->string('type', 20); // to_decision | to_reasons
            $table->string('rule', 40)->default('Rule 11');
            $table->date('opened_on');
            $table->date('due_on');
            $table->date('filed_on')->nullable();
            $table->string('outcome', 20)->nullable(); // pending | allowed | dismissed | withdrawn
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['taxation_id', 'type']);
            $table->index(['firm_id', 'due_on']);
        });

        Schema::create('taxation_vouchers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('taxation_id')->constrained('taxations')->cascadeOnDelete();
            $table->foreignUuid('item_id')->nullable()->constrained('taxation_items')->nullOnDelete();
            $table->string('description')->nullable();
            $table->string('file_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->string('path');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('taxation_id');
        });

        Schema::create('taxation_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('taxation_id')->constrained('taxations')->cascadeOnDelete();
            $table->foreignUuid('bill_id')->constrained('bills')->restrictOnDelete();
            $table->string('type', 40);
            $table->string('number', 40);
            $table->date('issued_on');
            $table->jsonb('details');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('taxation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taxation_certificates');
        Schema::dropIfExists('taxation_vouchers');
        Schema::dropIfExists('taxation_objections');
        Schema::dropIfExists('taxation_items');
        Schema::dropIfExists('taxations');
    }
};