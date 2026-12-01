<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Temporary state, one row per account with recent failed sign-ins. Removed by auth-security:prune once expires_at passes.
        Schema::create('account_login_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('first_failed_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('lock_expiry_logged_at')->nullable();
            $table->json('recent_ips')->nullable();
            $table->timestamp('user_notified_at')->nullable();
            $table->timestamp('admin_notified_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        // Administrative blocks, separate from automatic lockouts. A row is active until unblocked_at is set or expires_at passes.
        Schema::create('manual_account_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('unblocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('unblocked_at')->nullable();
            $table->string('unblock_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'unblocked_at']);
        });

        // One row per IP address (normalised, IPv4 or IPv6). Re-blocking updates the row; the history is in the audit log.
        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('ip', 45)->unique();
            $table->unsignedTinyInteger('version');
            $table->string('severity', 20)->default('high');
            $table->string('source', 20); // automatic | manual
            $table->string('reason', 500);
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->unsignedInteger('targeted_accounts')->default(0);
            $table->timestamp('first_detected_at')->nullable();
            $table->timestamp('last_detected_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('unblocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('unblocked_at')->nullable();
            $table->string('unblock_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_blocks');
        Schema::dropIfExists('manual_account_blocks');
        Schema::dropIfExists('account_login_states');
    }
};
