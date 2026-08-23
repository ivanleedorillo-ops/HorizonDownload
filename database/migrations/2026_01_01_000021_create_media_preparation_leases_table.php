<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // MySQL/MariaDB auto-commits DDL, so a failed lease-table creation can
        // leave the mutex table behind even though this migration is pending.
        if (!Schema::hasTable('media_preparation_mutexes')) {
            Schema::create('media_preparation_mutexes', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->string('name', 64)->unique();
                $table->timestamps();
            });
        }

        // Seed the singleton mutex row for atomic concurrency serialization
        DB::table('media_preparation_mutexes')->insertOrIgnore([
            'id' => 1,
            'name' => 'global_concurrency_gate',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (!Schema::hasTable('media_preparation_leases')) {
            Schema::create('media_preparation_leases', function (Blueprint $table) {
                $table->id();
                $table->foreignId('preparation_id')->unique()->constrained('media_preparations')->cascadeOnDelete();
                $table->string('attempt_token', 64)->unique();
                $table->unsignedInteger('worker_pid')->nullable();
                // Explicit DATETIME columns avoid MariaDB's legacy implicit
                // TIMESTAMP defaults. The application always supplies them.
                $table->dateTime('acquired_at');
                $table->dateTime('heartbeat_at');
                $table->dateTime('expires_at')->index();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media_preparation_leases');
        Schema::dropIfExists('media_preparation_mutexes');
    }
};
