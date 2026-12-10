<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7. The audit trail (api-contract section 14): one append-only table. Nothing edits or deletes an entry, and on
 * Postgres a trigger refuses UPDATE and DELETE (SQLite has no equivalent, so there the model is the only guard).
 *
 * The record ids are plain strings, not foreign keys: an entry must outlive the matter, bill or client it describes,
 * and a malformed `filter[bill_id]` must never be a database type error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            // A ULID: it sorts by creation time, so entries made in the same instant keep their order.
            $table->ulid('id')->primary();
            $table->uuid('firm_id')->index();

            // The user's opaque public id (null = the system, e.g. the scheduler deeming a bill agreed) and their name then.
            $table->string('actor_id', 40)->nullable();
            $table->string('actor_name')->nullable();

            $table->string('subject_type', 30);
            $table->string('subject_id', 40);
            $table->string('subject_label')->nullable();
            $table->string('action', 50);
            $table->json('changes');
            $table->text('reason')->nullable();
            $table->boolean('milestone')->default(false);

            // So a bill's, matter's or client's tab can list everything about its record.
            $table->string('matter_id', 36)->nullable();
            $table->string('client_id', 36)->nullable();
            $table->string('bill_id', 36)->nullable();

            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(['firm_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index('bill_id');
            $table->index('matter_id');
            $table->index('client_id');
            $table->index('action');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION audit_logs_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'audit_logs is append-only: % is not allowed', TG_OP USING ERRCODE = 'integrity_constraint_violation';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs
                    FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_append_only ON audit_logs; DROP FUNCTION IF EXISTS audit_logs_append_only();');
        }

        Schema::dropIfExists('audit_logs');
    }
};