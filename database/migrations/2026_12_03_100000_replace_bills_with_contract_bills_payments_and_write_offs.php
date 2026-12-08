<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6. Replaces the first-generation billing tables (bills assembled from chargeable items, bill lines, bill events,
 * payments, fee agreements, matter classifications) with the contract's bills, payments and write-offs
 * (api-contract sections 8 and 9). The old tables held demo data only, so nothing is converted.
 *
 * Once a bill is issued its content and its `issued_snapshot` cannot change. The model enforces that and, on Postgres,
 * so does a trigger.
 */
return new class extends Migration
{
    /** Columns frozen once `issued_snapshot` is set (everything that is on the printed fee note, plus the soft delete). */
    private const FROZEN = [
        'number', 'version', 'client_id', 'matter_id', 'estimate_id', 'matter_type', 'schedule', 'matter_date', 'basis', 'inputs',
        'adjustments', 'add_ons', 'hourly', 'negotiated_fee_cents', 'litigation', 'disbursements', 'result_snapshot',
        'order_version_id', 'subtotal_cents', 'vat_cents', 'disbursements_cents', 'total_cents', 'wht_memo_cents',
        'issued_snapshot', 'issued_on', 'delivered_on', 'deemed_agreed_on', 'issued_by', 'deleted_at',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS bill_lines_guard_locked ON bill_lines; DROP TRIGGER IF EXISTS bills_guard_locked ON bills;');
        }

        Schema::dropIfExists('bill_events');
        Schema::dropIfExists('bill_lines');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('chargeable_items');
        Schema::dropIfExists('bills');
        Schema::dropIfExists('fee_agreements');
        Schema::dropIfExists('matter_classifications');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS bill_lines_guard_locked(); DROP FUNCTION IF EXISTS bills_guard_locked();');
        }

        Schema::create('bills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();

            // Assigned at issue. A revision keeps the number and raises the version.
            $table->string('number', 40)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignUuid('supersedes_id')->nullable()->constrained('bills')->nullOnDelete();
            $table->text('revision_reason')->nullable();

            $table->foreignUuid('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignUuid('matter_id')->constrained('matters')->restrictOnDelete();
            $table->foreignUuid('estimate_id')->nullable()->constrained('estimates')->nullOnDelete();

            $table->string('matter_type', 40);
            $table->unsignedTinyInteger('schedule');
            $table->date('matter_date');
            $table->string('basis', 30);
            $table->jsonb('inputs');
            $table->jsonb('adjustments');
            $table->jsonb('add_ons');
            $table->jsonb('hourly')->nullable();
            $table->bigInteger('negotiated_fee_cents')->nullable();
            $table->jsonb('litigation')->nullable();
            $table->jsonb('disbursements');

            // The engine's answer when last saved; never recalculated.
            $table->jsonb('result_snapshot');
            $table->foreignUuid('order_version_id')->constrained('aro_versions');
            $table->bigInteger('subtotal_cents');
            $table->bigInteger('vat_cents');
            $table->bigInteger('disbursements_cents')->default(0);
            $table->bigInteger('total_cents');
            $table->bigInteger('wht_memo_cents')->default(0);

            // Set by the taxation decision (Phase 8).
            $table->bigInteger('allowed_total_cents')->nullable();
            $table->date('taxed_on')->nullable();
            $table->uuid('taxation_id')->nullable();

            $table->string('status', 20)->default('draft');
            $table->date('issued_on')->nullable();
            $table->date('delivered_on')->nullable();
            $table->date('deemed_agreed_on')->nullable();
            $table->date('agreed_on')->nullable();
            $table->string('agreement_basis', 10)->nullable();
            $table->date('disputed_on')->nullable();
            $table->text('dispute_reason')->nullable();
            $table->date('taxation_applied_for_on')->nullable();
            $table->date('interest_claimed_on')->nullable();

            $table->jsonb('issued_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->text('floor_override_reason')->nullable();
            $table->string('floor_overridden_by_name')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['firm_id', 'number', 'version']);
            $table->index(['firm_id', 'status']);
            $table->index(['firm_id', 'matter_id']);
            $table->index(['firm_id', 'client_id']);
            $table->index(['firm_id', 'created_by']);
            $table->index(['firm_id', 'issued_on']);
            $table->index(['firm_id', 'deemed_agreed_on']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bill_id')->constrained('bills')->restrictOnDelete();
            $table->foreignUuid('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignUuid('matter_id')->nullable()->constrained('matters')->restrictOnDelete();
            $table->string('number', 40);
            // 1, 2, 3... per bill, assigned under the bill's row lock: the order payments are applied in.
            $table->unsignedInteger('position');
            $table->bigInteger('amount_cents');
            $table->date('paid_on');
            $table->string('method', 10);
            $table->string('reference')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            // A void is a reversal: the row stays.
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['firm_id', 'number']);
            $table->unique(['bill_id', 'position']);
            $table->index(['firm_id', 'paid_on']);
            $table->index(['bill_id', 'voided_at']);
        });

        Schema::create('write_offs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bill_id')->constrained('bills')->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->text('reason');
            $table->date('written_off_on');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('bill_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            $changed = implode(" OR\n                        ", array_map(fn (string $c) => "NEW.{$c} IS DISTINCT FROM OLD.{$c}", self::FROZEN));

            DB::unprepared(<<<SQL
                CREATE OR REPLACE FUNCTION bills_guard_issued() RETURNS trigger AS \$\$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF OLD.issued_snapshot IS NOT NULL THEN
                            RAISE EXCEPTION 'bill % is issued and cannot be deleted; revise it instead', OLD.id;
                        END IF;
                        RETURN OLD;
                    END IF;

                    IF OLD.issued_snapshot IS NOT NULL AND (
                        {$changed}
                    ) THEN
                        RAISE EXCEPTION 'bill % is issued and cannot be edited; revise it instead', OLD.id;
                    END IF;
                    RETURN NEW;
                END;
                \$\$ LANGUAGE plpgsql;

                CREATE TRIGGER bills_guard_issued BEFORE UPDATE OR DELETE ON bills
                    FOR EACH ROW EXECUTE FUNCTION bills_guard_issued();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS bills_guard_issued ON bills; DROP FUNCTION IF EXISTS bills_guard_issued();');
        }

        Schema::dropIfExists('write_offs');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('bills');
    }
};