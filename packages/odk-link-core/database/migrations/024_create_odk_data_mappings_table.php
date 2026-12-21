<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_data_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('odk_templates')->restrictOnDelete();
            OwnerColumns::sharedOrOwned($table);
            $table->string('path', 500)->collation('utf8mb4_bin')->default('');
            $table->foreignId('data_table_id')->constrained('odk_data_tables')->restrictOnDelete();
            $table->boolean('is_override')->default(false);
            $table->timestamps();

            $table->unique(['template_id', 'owner_key', 'path']);
            $table->index('data_table_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_data_mappings');
    }
};
