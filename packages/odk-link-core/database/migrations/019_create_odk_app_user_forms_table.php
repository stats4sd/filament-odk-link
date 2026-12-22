<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_app_user_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('app_user_id')->constrained('odk_app_users')->cascadeOnDelete();
            $table->foreignId('form_id')->constrained('odk_forms')->cascadeOnDelete();
            $table->dateTime('central_assigned_at')->nullable();
            $table->timestamps();

            $table->unique(['app_user_id', 'form_id']);
            $table->index('form_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_app_user_forms');
    }
};
