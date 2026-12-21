<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_survey_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('module_variant_id')->constrained('odk_module_variants')->cascadeOnDelete();
            $table->string('name')->collation('utf8mb4_bin');
            $table->string('type');
            $table->unsignedInteger('position');
            $table->string('path', 500)->collation('utf8mb4_bin')->default('');
            $table->foreignId('choice_list_id')->nullable()->constrained('odk_choice_lists')->restrictOnDelete();
            $table->string('attachment_name')->collation('utf8mb4_bin')->nullable();
            $table->text('relevant')->nullable();
            $table->text('constraint')->nullable();
            $table->text('calculation')->nullable();
            $table->text('required')->nullable();
            $table->text('read_only')->nullable();
            $table->text('default')->nullable();
            $table->text('repeat_count')->nullable();
            $table->text('appearance')->nullable();
            $table->text('parameters')->nullable();
            $table->text('choice_filter')->nullable();
            $table->text('trigger')->nullable();
            $table->json('extra');
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['module_variant_id', 'name']);
            $table->index(['module_variant_id', 'position']);
            $table->index('choice_list_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_survey_rows');
    }
};
