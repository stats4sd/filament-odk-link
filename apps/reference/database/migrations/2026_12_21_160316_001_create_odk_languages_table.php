<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_languages', function (Blueprint $table) {
            $table->id();
            $table->string('tag', 35);
            $table->string('name');
            $table->timestamps();

            $table->unique('tag');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_languages');
    }
};
