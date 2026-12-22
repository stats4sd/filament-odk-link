<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_app_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('odk_projects')->restrictOnDelete();
            $table->string('display_name');
            $table->string('scope', 16);
            $table->unsignedInteger('central_id')->nullable();
            $table->text('token')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->unsignedBigInteger('shared_key')->storedAs("if(`scope` = 'owner' and `revoked_at` is null, `project_id`, null)");
            $table->timestamps();

            $table->unique('shared_key');
            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_app_users');
    }
};
