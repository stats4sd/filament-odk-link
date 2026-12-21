<?php

namespace Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\Pages;

use Filament\Resources\Pages\CreateRecord;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\LanguageResource;

class CreateLanguage extends CreateRecord
{
    protected static string $resource = LanguageResource::class;

    protected function getRedirectUrl(): string
    {
        return LanguageResource::getUrl('index');
    }
}
