<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_projects', function (Blueprint $table) {
            $table->id();
            OwnerColumns::sharedOrOwned($table);
            $table->unsignedInteger('central_project_id')->nullable();
            $table->string('name');
            $table->dateTime('archived_at')->nullable();
            $table->timestamps();

            $table->unique('owner_key');
            $table->unique('central_project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_projects');
    }
};
