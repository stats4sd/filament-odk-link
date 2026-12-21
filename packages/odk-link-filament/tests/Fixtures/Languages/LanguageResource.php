<?php

namespace Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages;

use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\Pages\CreateLanguage;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\Pages\EditLanguage;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\Pages\ListLanguages;

/**
 * Test-only. The package ships no resource until the runtime UI is rebuilt, so this stock resource over a
 * core model keeps the harness proof alive: a Filament form submit and a page action run against the new
 * schema on MySQL. It is registered by the test panel provider and never by the plugin.
 */
class LanguageResource extends Resource
{
    protected static ?string $model = Language::class;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('tag')
                ->required()
                ->maxLength(35)
                ->unique(ignoreRecord: true),
            TextInput::make('name')
                ->required()
                ->maxLength(255),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tag'),
                TextColumn::make('name'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLanguages::route('/'),
            'create' => CreateLanguage::route('/create'),
            'edit' => EditLanguage::route('/{record}/edit'),
        ];
    }
}
