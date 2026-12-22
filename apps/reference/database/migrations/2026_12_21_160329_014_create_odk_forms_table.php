<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('odk_templates')->restrictOnDelete();
            OwnerColumns::required($table);
            $table->string('title');
            $table->string('central_form_id', 64)->collation('utf8mb4_bin');
            $table->dateTime('stale_since')->nullable();
            $table->string('stale_reason', 64)->nullable();
            $table->dateTime('last_polled_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'owner_id']);
            $table->unique(['owner_id', 'central_form_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_forms');
    }
};
