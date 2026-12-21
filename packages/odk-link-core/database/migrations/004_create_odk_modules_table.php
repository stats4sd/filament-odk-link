<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('odk_templates')->restrictOnDelete();
            OwnerColumns::sharedOrOwned($table);
            $table->string('key', 100)->collation('utf8mb4_bin');
            $table->string('label');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_optional')->default(false);
            $table->boolean('is_replaceable')->default(false);
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'owner_key', 'key']);
            $table->index(['template_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_modules');
    }
};
