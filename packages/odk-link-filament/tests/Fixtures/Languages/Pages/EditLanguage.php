<?php

namespace Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\LanguageResource;

class EditLanguage extends EditRecord
{
    protected static string $resource = LanguageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
