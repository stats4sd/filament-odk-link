<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\HostTables;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_operations', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 32);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->foreignId('parent_id')->nullable()->constrained('odk_operations')->nullOnDelete();
            $table->string('type', 32);
            $table->string('lock_kind', 32);
            $table->string('active_lock', 32)->nullable();
            $table->string('status', 16);
            $table->string('step', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedInteger('lock_version')->default(0);
            $table->json('counts');
            $table->json('errors');
            $table->json('context');
            $table->string('failure_code', 64)->nullable();
            $table->string('cause_key', 191)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->dateTime('queued_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('heartbeat_at')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('notified_at')->nullable();
            $table->timestamps();

            $table->foreign('owner_id')->references(HostTables::ownerKeyName())->on(HostTables::ownerTable())->restrictOnDelete();
            $table->foreign('requested_by')->references(HostTables::userKeyName())->on(HostTables::userTable())->nullOnDelete();
            $table->unique(['subject_type', 'subject_id', 'active_lock'], 'odk_operations_active_lock_unique');
            $table->index(['subject_type', 'subject_id', 'id']);
            $table->index(['owner_id', 'id']);
            $table->index(['status', 'expires_at']);
            $table->index(['cause_key', 'notified_at']);
            $table->index('parent_id');
        });

        // The schema builder has no API for check constraints. Terminal runs hold no lock; unfinished runs hold one.
        DB::statement('ALTER TABLE `odk_operations` ADD CONSTRAINT `odk_operations_lock_matches_state` CHECK ((`active_lock` IS NULL) = (`finished_at` IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_operations');
    }
};
