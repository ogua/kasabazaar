<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ItemTypeResource\Pages;
use App\Models\ItemType;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

/**
 * The kinds of thing people ship. One size, guide price, usual goods value and duty rate here
 * serves every product of that kind, the website estimator and the import tax on invoices.
 */
class ItemTypeResource extends Resource
{
    protected static ?string $model = ItemType::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube-transparent';

    protected static ?string $navigationLabel = 'Item Types & Sizes';

    protected static ?int $navigationSort = 7;

    protected static bool $isScopedToTenant = false;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Item type')
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (?string $state, Forms\Set $set, string $operation) => $operation === 'create' ? $set('slug', Str::slug((string) $state)) : null),

                    Forms\Components\TextInput::make('slug')
                        ->label('Code')
                        ->required()
                        ->maxLength(255)
                        ->unique(ignoreRecord: true)
                        ->disabledOn('edit')
                        ->helperText('Used to recognise new products by name. It cannot be changed later.'),

                    Forms\Components\Select::make('group')
                        ->options(ItemType::GROUPS)
                        ->required()
                        ->native(false),

                    Forms\Components\TextInput::make('icon')
                        ->maxLength(60)
                        ->placeholder('fa-box')
                        ->helperText('Font Awesome icon shown on the website.'),
                ])
                ->columns(2),

            Forms\Components\Section::make('Size of one, packed')
                ->description('Outer size and weight. The container fill calculator is only as good as these.')
                ->schema([
                    self::measure('length_in', 'Length', 'in'),
                    self::measure('width_in', 'Width', 'in'),
                    self::measure('height_in', 'Height', 'in'),
                    self::measure('weight_lb', 'Weight', 'lb'),
                    Forms\Components\Toggle::make('stackable')
                        ->label('Other things can be stacked on it')
                        ->default(true)
                        ->columnSpanFull(),
                ])
                ->columns(4),

            Forms\Components\Section::make('Price and tax')
                ->schema([
                    Forms\Components\TextInput::make('price_usd')
                        ->label('Guide shipping price')
                        ->prefix('$')
                        ->numeric()
                        ->minValue(0)
                        ->helperText('For one. Shown to the public. Leave blank to say "price on request".'),

                    Forms\Components\TextInput::make('typical_value_usd')
                        ->label('Usual goods value')
                        ->prefix('$')
                        ->numeric()
                        ->minValue(0)
                        ->helperText('What one is worth, used for tax when the client gives no value.'),

                    Forms\Components\TextInput::make('duty_percent')
                        ->label('Import duty (commercial goods)')
                        ->suffix('%')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100)
                        ->default(20)
                        ->required(),
                ])
                ->columns(3),

            Forms\Components\Section::make('Where it is used')
                ->schema([
                    Forms\Components\Toggle::make('show_on_website')->default(true),
                    Forms\Components\Toggle::make('is_featured')->label('Homepage quick pick'),
                    Forms\Components\Toggle::make('is_vehicle')->helperText('Duty is estimated, not billed, until customs assesses it.'),
                    Forms\Components\Toggle::make('is_goods')->label('Is a real item')->default(true)->helperText('Off for fees and charges: no size, no tax.'),
                    Forms\Components\TextInput::make('sort')->label('Order')->numeric()->default(0),
                ])
                ->columns(5),
        ]);
    }

    private static function measure(string $name, string $label, string $unit): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make($name)
            ->label($label)
            ->suffix($unit)
            ->numeric()
            ->minValue(0.1)
            ->maxValue(99999);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->paginated([25, 50, 100])
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (ItemType $record): string => ItemType::GROUPS[$record->group] ?? $record->group),

                Tables\Columns\TextColumn::make('size')
                    ->label('Size (L × W × H in)')
                    ->state(fn (ItemType $record): ?string => $record->length_in
                        ? implode(' × ', array_map(fn (float $side): string => rtrim(rtrim(number_format($side, 1), '0'), '.'), [$record->length_in, $record->width_in, $record->height_in]))
                        : null)
                    ->placeholder('No size'),

                Tables\Columns\TextColumn::make('volume')
                    ->label('Cubic feet')
                    ->state(fn (ItemType $record): ?string => $record->length_in ? number_format($record->cubicFeet(), 1) : null)
                    ->placeholder('—')
                    ->alignEnd(),

                Tables\Columns\TextColumn::make('weight_lb')->label('Weight')->suffix(' lb')->numeric()->placeholder('—')->alignEnd()->sortable(),
                Tables\Columns\TextInputColumn::make('price_usd')->label('Guide price $')->type('number')->rules(['nullable', 'numeric', 'min:0'])->sortable(),
                Tables\Columns\TextColumn::make('typical_value_usd')->label('Goods value')->money('USD')->placeholder('—')->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('duty_percent')->label('Duty')->suffix('%')->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('products_count')->counts('products')->label('Products')->alignEnd()->sortable(),
                Tables\Columns\IconColumn::make('show_on_website')->label('Website')->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('group')->options(ItemType::GROUPS),
                Tables\Filters\TernaryFilter::make('show_on_website')->label('On the website'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->hidden(fn (ItemType $record): bool => $record->products_count > 0),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListItemTypes::route('/'),
            'create' => Pages\CreateItemType::route('/create'),
            'edit' => Pages\EditItemType::route('/{record}/edit'),
        ];
    }
}
