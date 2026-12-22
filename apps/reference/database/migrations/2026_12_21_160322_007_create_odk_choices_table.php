<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('choice_list_id')->constrained('odk_choice_lists')->restrictOnDelete();
            OwnerColumns::sharedOrOwned($table);
            $table->string('name')->collation('utf8mb4_bin');
            $table->string('filter_key')->collation('utf8mb4_bin')->default('');
            $table->unsignedInteger('position')->default(0);
            $table->json('extra');
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['choice_list_id', 'owner_key', 'name', 'filter_key'], 'odk_choices_natural_unique');
            $table->index(['choice_list_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_choices');
    }
};
