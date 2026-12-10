<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7. In-app notifications (api-contract section 13) and each user's email preferences.
 *
 * `key` is unique per user, so the daily job can run twice, or after a missed day, without sending anything twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('firm_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('key', 191);
            $table->string('type', 40);
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('link_kind', 20)->nullable();
            $table->string('link_id', 36)->nullable();
            $table->json('data')->nullable();

            $table->timestamp('read_at')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'key']);
            $table->index(['user_id', 'read_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_reminders_enabled')->default(false);
            // { type: bool }; a type that is absent is on.
            $table->json('notification_types')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email_reminders_enabled', 'notification_types']);
        });

        Schema::dropIfExists('user_notifications');
    }
};