<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\HostTables;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_entities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_list_id')->constrained('odk_entity_lists')->restrictOnDelete();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->char('uuid', 36);
            $table->string('label', 500);
            $table->json('properties');
            $table->string('origin', 16)->default('platform');
            $table->foreignId('submission_id')->nullable()->constrained('odk_submissions')->nullOnDelete();
            $table->unsignedInteger('central_version')->nullable();
            $table->dateTime('pushed_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->timestamps();

            $table->foreign('owner_id')->references(HostTables::ownerKeyName())->on(HostTables::ownerTable())->restrictOnDelete();
            $table->unique(['entity_list_id', 'uuid']);
            $table->index(['entity_list_id', 'owner_id']);
            $table->index('submission_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_entities');
    }
};
