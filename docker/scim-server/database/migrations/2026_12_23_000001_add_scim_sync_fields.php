<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            if (!Schema::hasColumn('users', 'external_id')) {
                $table->string('external_id')->nullable()->index();
            }
            if (!Schema::hasColumn('users', 'given_name')) {
                $table->string('given_name')->nullable();
            }
            if (!Schema::hasColumn('users', 'family_name')) {
                $table->string('family_name')->nullable();
            }
            if (!Schema::hasColumn('users', 'emails')) {
                $table->json('emails')->nullable();
            }
        });

        Schema::table('groups', function (Blueprint $table) {
            if (!Schema::hasColumn('groups', 'external_id')) {
                $table->string('external_id')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn('external_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['external_id', 'given_name', 'family_name', 'emails']);
        });
    }
};
