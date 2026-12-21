<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_entity_lists', function (Blueprint $table) {
            $table->id();
            OwnerColumns::sharedOrOwned($table);
            $table->string('name')->collation('utf8mb4_bin');
            $table->json('properties');
            $table->string('delivery', 16)->default('csv');
            $table->dateTime('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_key', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_entity_lists');
    }
};
