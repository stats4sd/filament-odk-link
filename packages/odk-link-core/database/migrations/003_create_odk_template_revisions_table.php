<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\HostTables;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_template_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('odk_templates')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->char('checksum', 64);
            $table->string('original_filename');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('imported_at')->nullable();
            $table->timestamps();

            $table->foreign('created_by')->references(HostTables::userKeyName())->on(HostTables::userTable())->nullOnDelete();
            $table->unique(['template_id', 'number']);
            $table->index(['template_id', 'checksum']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_template_revisions');
    }
};
