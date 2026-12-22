<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_texts', function (Blueprint $table) {
            $table->id();
            $table->string('item_type', 32);
            $table->unsignedBigInteger('item_id');
            $table->string('field', 32);
            $table->foreignId('language_id')->constrained('odk_languages')->restrictOnDelete();
            OwnerColumns::sharedOrOwned($table);
            $table->text('text');
            $table->char('source_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['item_type', 'item_id', 'field', 'language_id', 'owner_key'], 'odk_texts_natural_unique');
            $table->index('owner_id');
            $table->index('language_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_texts');
    }
};
