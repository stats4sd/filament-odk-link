<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('odk_submissions')->cascadeOnDelete();
            $table->string('source_path', 500)->collation('utf8mb4_bin')->default('');
            OwnerColumns::required($table);
            $table->foreignId('data_table_id')->constrained('odk_data_tables')->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('odk_records')->cascadeOnDelete();
            $table->unsignedInteger('submission_revision');
            $table->json('values');
            $table->timestamps();

            $table->unique(['submission_id', 'source_path']);
            $table->index(['data_table_id', 'owner_id', 'id']);
            $table->index('parent_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_records');
    }
};
