<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\ChangesSchema;

uses(ChangesSchema::class);

class Organisation extends Team
{
    protected $table = 'organisations';
}

it('creates foreign keys against an alternate configured owner table', function () {
    config()->set('odk-link.models.form_owner', Organisation::class);
    Schema::create('organisations', function (Blueprint $table) {
        $table->id();
    });
    // Other package tables reference odk_forms, so it cannot be dropped with foreign key checks on.
    Schema::withoutForeignKeyConstraints(fn () => Schema::drop('odk_forms'));
    (require __DIR__ . '/../../database/migrations/014_create_odk_forms_table.php')->up();
    $ownerKey = collect(Schema::getForeignKeys('odk_forms'))->first(fn (array $key) => $key['columns'] === ['owner_id']);
    expect($ownerKey['foreign_table'])->toBe('organisations');
});
