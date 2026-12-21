<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Stats4sd\OdkLink\Core\Models\OdkLink\Platform;

/**
 * Everything the seeded database needs from the package side, kept apart from the
 * host seeding so Part C milestone C2 can replace it without touching teams, users or roles.
 */
class OdkLinkSeeder extends Seeder
{
    public function run(): void
    {
        // XlsformTemplateResource::getFormOwner() returns Platform::first(). The package's own
        // PlatformSeeder returns early when ODK_URL is empty, so create the row here.
        if (! Platform::query()->exists()) {
            Platform::query()->create();
        }
    }
}
