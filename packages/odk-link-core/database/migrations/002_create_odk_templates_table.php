<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_templates', function (Blueprint $table) {
            $table->id();
            OwnerColumns::sharedOrOwned($table);
            $table->string('title');
            $table->json('settings');
            $table->foreignId('default_language_id')->nullable()->constrained('odk_languages')->restrictOnDelete();
            $table->string('central_form_id', 64)->collation('utf8mb4_bin');
            $table->dateTime('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique('central_form_id');
            $table->index('owner_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_templates');
    }
};
