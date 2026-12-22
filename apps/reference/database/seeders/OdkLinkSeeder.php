<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/** The package side of seeding: the reference languages, through the package's own installer. Nothing else. */
class OdkLinkSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('odk-link:install-languages');
    }
}
