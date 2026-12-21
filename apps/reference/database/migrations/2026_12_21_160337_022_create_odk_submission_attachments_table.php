<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_submission_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('odk_submissions')->cascadeOnDelete();
            $table->string('name')->collation('utf8mb4_bin');
            $table->dateTime('fetched_at')->nullable();
            $table->timestamps();

            $table->unique(['submission_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_submission_attachments');
    }
};
