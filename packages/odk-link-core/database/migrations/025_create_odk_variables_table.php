<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_variables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('data_table_id')->constrained('odk_data_tables')->restrictOnDelete();
            OwnerColumns::sharedOrOwned($table);
            $table->string('name')->collation('utf8mb4_bin');
            $table->string('label', 500)->nullable();
            $table->string('type', 64);
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('choice_list_id')->nullable()->constrained('odk_choice_lists')->nullOnDelete();
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['data_table_id', 'owner_key', 'name']);
            $table->index(['data_table_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_variables');
    }
};
