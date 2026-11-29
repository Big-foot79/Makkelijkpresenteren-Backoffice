<?php

namespace App\Filament\Resources\AttributeMappings;

use App\Filament\Resources\AttributeMappings\Pages\ManageAttributeMappings;
use App\Models\AttributeMapping;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Which Icecat features fill which WooCommerce attribute; managed here instead of in code. */
class AttributeMappingResource extends Resource
{
    protected static ?string $model = AttributeMapping::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 30;

    protected static ?string $modelLabel = 'attribuut';

    protected static ?string $pluralModelLabel = 'attributenmapping';

    protected static ?string $navigationLabel = 'Attributenmapping';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('attribute')->label('Attribuut in de webshop')->required()->maxLength(100),
            TagsInput::make('features')
                ->label('Icecat-kenmerk(en)')
                ->required()
                ->helperText('De Nederlandse namen zoals Icecat ze geeft (zie "Alle Icecat-kenmerken" op een productscherm). Het eerste gevulde kenmerk telt.'),
            Toggle::make('combine')
                ->label('Samenvoegen')
                ->helperText('Alle gevulde kenmerken in één waarde: "naam: waarde | naam: waarde" (bijv. kijkhoek horizontaal en verticaal).'),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->reorderable('sort')
            ->defaultSort('sort')
            ->paginated(false)
            ->description('Bij verrijken met Icecat worden deze attributen gevuld. De volgorde is de volgorde op de productpagina.')
            ->columns([
                TextColumn::make('attribute')->label('Attribuut')->searchable(),
                TextColumn::make('features')->label('Icecat-kenmerk(en)')->badge()->separator(','),
                IconColumn::make('combine')->label('Samenvoegen')->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAttributeMappings::route('/')];
    }
}
