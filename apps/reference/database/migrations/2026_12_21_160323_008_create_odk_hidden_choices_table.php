<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_hidden_choices', function (Blueprint $table) {
            $table->id();
            OwnerColumns::required($table);
            $table->foreignId('choice_id')->constrained('odk_choices')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['owner_id', 'choice_id']);
            $table->index('choice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_hidden_choices');
    }
};
