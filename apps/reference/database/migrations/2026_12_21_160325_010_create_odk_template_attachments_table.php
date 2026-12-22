<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_template_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('odk_templates')->cascadeOnDelete();
            $table->string('name')->collation('utf8mb4_bin');
            $table->string('source', 16);
            $table->foreignId('choice_list_id')->nullable()->constrained('odk_choice_lists')->restrictOnDelete();
            $table->string('entity_list_name')->collation('utf8mb4_bin')->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_template_attachments');
    }
};
