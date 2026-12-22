<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('odk_forms')->restrictOnDelete();
            $table->foreignId('form_build_id')->nullable()->constrained('odk_form_builds')->restrictOnDelete();
            $table->string('central_id')->collation('utf8mb4_bin');
            $table->string('current_instance_id')->collation('utf8mb4_bin');
            $table->string('central_version', 64)->collation('utf8mb4_bin');
            $table->string('review_state', 16)->nullable();
            $table->unsignedInteger('submitter_id')->nullable();
            $table->string('submitter_name')->nullable();
            $table->string('device_id')->nullable();
            $table->dateTime('submitted_at', 3);
            $table->dateTime('central_updated_at', 3)->nullable();
            $table->unsignedInteger('edit_count')->default(0);
            $table->unsignedInteger('attachments_expected')->default(0);
            $table->unsignedInteger('attachments_present')->default(0);
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('records_revision')->nullable();
            $table->unsignedInteger('host_revision')->nullable();
            $table->json('content');
            $table->timestamps();

            $table->unique(['form_id', 'central_id']);
            $table->index(['form_id', 'submitted_at']);
            $table->index('form_build_id');
            $table->index(['form_id', 'review_state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_submissions');
    }
};
