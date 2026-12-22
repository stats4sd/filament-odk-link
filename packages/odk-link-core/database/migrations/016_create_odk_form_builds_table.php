<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\HostTables;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_form_builds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained('odk_forms')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('central_version', 64)->collation('utf8mb4_bin');
            $table->foreignId('template_revision_id')->constrained('odk_template_revisions')->restrictOnDelete();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->char('input_hash', 64);
            $table->char('mapping_hash', 64);
            $table->json('manifest');
            $table->json('mapping');
            $table->json('schema')->nullable();
            $table->string('step', 32)->default('built');
            $table->json('progress');
            $table->dateTime('deployed_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();

            $table->foreign('requested_by')->references(HostTables::userKeyName())->on(HostTables::userTable())->nullOnDelete();
            $table->unique(['form_id', 'number']);
            $table->unique(['form_id', 'central_version']);
            $table->index(['form_id', 'input_hash']);
            $table->index('template_revision_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_form_builds');
    }
};
