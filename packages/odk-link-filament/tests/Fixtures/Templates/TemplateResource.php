<?php

namespace Stats4sd\OdkLink\Filament\Tests\Fixtures\Templates;

use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Templates\Pages\ListTemplates;

/**
 * Test-only. A resource as a host or a later milestone might write it without thinking about deletion: a
 * stock delete action and a stock bulk delete over a guarded core model. It is registered by the test panel
 * provider and never by the plugin.
 */
class TemplateResource extends Resource
{
    protected static ?string $model = Template::class;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title'),
            ])
            ->recordActions([
                DeleteAction::make(),
            ])
            ->toolbarActions([
                DeleteBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTemplates::route('/'),
        ];
    }
}
