<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_form_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('odk_forms')->cascadeOnDelete();
            $table->foreignId('module_id')->constrained('odk_modules')->restrictOnDelete();
            $table->boolean('included')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['form_id', 'module_id']);
            $table->index(['form_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_form_modules');
    }
};
