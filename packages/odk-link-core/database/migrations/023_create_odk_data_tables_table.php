<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_data_tables', function (Blueprint $table) {
            $table->id();
            OwnerColumns::sharedOrOwned($table);
            $table->string('name')->collation('utf8mb4_bin');
            $table->string('label');
            $table->string('key_variable')->collation('utf8mb4_bin')->nullable();
            $table->timestamps();

            $table->unique(['owner_key', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_data_tables');
    }
};
