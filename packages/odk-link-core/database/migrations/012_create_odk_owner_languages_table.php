<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_owner_languages', function (Blueprint $table) {
            $table->id();
            OwnerColumns::required($table);
            $table->foreignId('language_id')->constrained('odk_languages')->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['owner_id', 'language_id']);
            $table->index(['owner_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_owner_languages');
    }
};
