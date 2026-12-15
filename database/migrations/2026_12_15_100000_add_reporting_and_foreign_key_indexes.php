<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 10 index review. Postgres does not index foreign keys by itself, so the
 * ones below serve two jobs: the reporting queries, and the "is anything still
 * pointing at this row?" check Postgres runs on every delete of the parent.
 * Indexes that already exist (firm_id + status, matter, client, issued_on,
 * deemed_agreed_on, bill_id + position, and so on) are not repeated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            // Ageing, the debtors report and the dashboard: payable statuses, bucketed by delivery date.
            $table->index(['firm_id', 'status', 'delivered_on'], 'bills_firm_status_delivered_idx');
            // Parent-delete checks (estimate deleted, earlier version deleted).
            $table->index('estimate_id', 'bills_estimate_idx');
            $table->index('supersedes_id', 'bills_supersedes_idx');
        });

        Schema::table('payments', function (Blueprint $table) {
            // Client statement, and the parent-delete check for clients.
            $table->index(['firm_id', 'client_id'], 'payments_firm_client_idx');
        });

        Schema::table('taxations', function (Blueprint $table) {
            // Client and matter delete checks, the client statement, and decisions by date for Reports 5 and 8.
            $table->index(['firm_id', 'client_id'], 'taxations_firm_client_idx');
            $table->index('matter_id', 'taxations_matter_idx');
            $table->index(['firm_id', 'decision_on'], 'taxations_firm_decision_idx');
        });

        Schema::table('taxation_certificates', function (Blueprint $table) {
            $table->index('bill_id', 'taxation_certificates_bill_idx');
        });
    }

    public function down(): void
    {
        Schema::table('taxation_certificates', fn (Blueprint $t) => $t->dropIndex('taxation_certificates_bill_idx'));
        Schema::table('taxations', function (Blueprint $t) {
            $t->dropIndex('taxations_firm_decision_idx');
            $t->dropIndex('taxations_matter_idx');
            $t->dropIndex('taxations_firm_client_idx');
        });
        Schema::table('payments', fn (Blueprint $t) => $t->dropIndex('payments_firm_client_idx'));
        Schema::table('bills', function (Blueprint $t) {
            $t->dropIndex('bills_supersedes_idx');
            $t->dropIndex('bills_estimate_idx');
            $t->dropIndex('bills_firm_status_delivered_idx');
        });
    }
};