<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_module_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('module_id')->constrained('odk_modules')->restrictOnDelete();
            OwnerColumns::sharedOrOwned($table);
            $table->string('managed_by', 8)->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->char('base_content_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['module_id', 'owner_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_module_variants');
    }
};
