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
    // Other package tables reference xlsforms, so it cannot be dropped with foreign key checks on.
    Schema::withoutForeignKeyConstraints(fn () => Schema::drop('xlsforms'));
    (require __DIR__ . '/../../database/migrations/002_create_xlsforms_table.php')->up();
    $ownerKey = collect(Schema::getForeignKeys('xlsforms'))->first(fn (array $key) => $key['columns'] === ['owner_id']);
    expect($ownerKey['foreign_table'])->toBe('organisations');
})->skip(restoreIn('C2a schema stage', 'C2a', 'L53, L82: retarget from xlsforms to odk_forms once the new migrations exist'));
