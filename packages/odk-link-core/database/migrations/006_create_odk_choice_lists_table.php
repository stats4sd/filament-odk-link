<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\OwnerColumns;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_choice_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('odk_templates')->restrictOnDelete();
            OwnerColumns::sharedOrOwned($table);
            $table->string('list_name')->collation('utf8mb4_bin');
            $table->boolean('owners_may_add')->default(false);
            $table->boolean('owners_may_hide')->default(false);
            $table->json('extra_fields');
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'owner_key', 'list_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_choice_lists');
    }
};
