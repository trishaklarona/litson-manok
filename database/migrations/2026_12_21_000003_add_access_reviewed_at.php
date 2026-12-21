<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the owner last marked the access-log warnings as reviewed (clears the badge). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'access_reviewed_at')) {
            Schema::table('users', fn (Blueprint $t) => $t->timestamp('access_reviewed_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'access_reviewed_at')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('access_reviewed_at'));
        }
    }
};
