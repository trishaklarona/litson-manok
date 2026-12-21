<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.deleted_at                    -> owner can delete a staff account (records keep the name)
 * users.last_login_at / last_seen_at  -> when the account last logged in / last used the system
 * login_activity                      -> access log: log in, log out, failed and blocked attempts, account changes
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'deleted_at')) {
            Schema::table('users', function (Blueprint $t) {
                $t->softDeletes();
                $t->timestamp('last_login_at')->nullable();
                $t->timestamp('last_seen_at')->nullable();
            });
        }

        if (!Schema::hasTable('login_activity')) {
            Schema::create('login_activity', function (Blueprint $t) {
                $t->bigIncrements('activity_id');
                $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->string('username', 50);          // as typed / at the time, kept even if the account is removed
                $t->string('event', 20);             // login, logout, failed, blocked, created, updated, password, deleted, restored
                $t->string('detail', 255)->nullable();
                $t->string('ip', 45)->nullable();
                $t->string('device', 100)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['user_id', 'created_at'], 'idx_login_activity_user');
                $t->index('created_at', 'idx_login_activity_time');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('login_activity');
        if (Schema::hasColumn('users', 'deleted_at')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['deleted_at', 'last_login_at', 'last_seen_at']));
        }
    }
};
