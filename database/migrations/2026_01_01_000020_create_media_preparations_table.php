<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('media_preparations', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 64)->unique();
            $table->string('access_token_hash', 64)->index();
            $table->string('current_attempt_token', 64)->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('source_url');
            $table->string('platform_slug', 64)->default('generic');
            $table->string('internal_format_id', 64);
            $table->string('status', 32)->default('queued')->index();
            $table->string('stage', 64)->default('queued');
            $table->unsignedTinyInteger('percent')->default(0);
            $table->string('message', 255)->nullable();
            $table->unsignedBigInteger('downloaded_bytes')->nullable();
            $table->unsignedBigInteger('total_bytes')->nullable();
            $table->unsignedBigInteger('speed_bytes_per_second')->nullable();
            $table->unsignedInteger('eta_seconds')->nullable();
            $table->string('output_filename', 255)->nullable();
            $table->unsignedBigInteger('output_filesize')->nullable();
            $table->string('download_ticket_id', 64)->nullable()->index();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('cancel_requested_at')->nullable()->index();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_progress_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media_preparations');
    }
};
