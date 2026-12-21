<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The three pointers that close a cycle (a template to its current revision, a form to its draft and
 * published builds). They are added last so every other migration creates, and drops, exactly one table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odk_templates', function (Blueprint $table) {
            $table->foreignId('current_revision_id')->nullable()->after('withdrawn_at')->constrained('odk_template_revisions')->restrictOnDelete();
        });

        Schema::table('odk_forms', function (Blueprint $table) {
            $table->foreignId('draft_build_id')->nullable()->after('closed_at')->constrained('odk_form_builds')->restrictOnDelete();
            $table->foreignId('published_build_id')->nullable()->after('draft_build_id')->constrained('odk_form_builds')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('odk_forms', function (Blueprint $table) {
            $table->dropForeign(['draft_build_id']);
            $table->dropForeign(['published_build_id']);
        });

        Schema::table('odk_forms', function (Blueprint $table) {
            $table->dropColumn(['draft_build_id', 'published_build_id']);
        });

        Schema::table('odk_templates', function (Blueprint $table) {
            $table->dropForeign(['current_revision_id']);
        });

        Schema::table('odk_templates', function (Blueprint $table) {
            $table->dropColumn('current_revision_id');
        });
    }
};
