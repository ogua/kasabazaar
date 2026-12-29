<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductResource\Pages;
use App\Models\ItemType;
use App\Models\Product;
use App\Services\ProductTypeMatcher;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    // protected static ?int $sort = 2;
    protected static ?int $navigationSort = 6;

    protected static bool $isScopedToTenant = false;

    public static function form(Form $form): Form
    {
        return $form
            ->schema(self::formself());
    }

    public static function productself(): array
    {
        return [
            Forms\Components\Section::make('')
                ->description('')
                ->schema([

                    Hidden::make('branch_id')
                        ->default(Filament::getTenant()?->id),

                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(self::suggestItemType(...)),

                    self::itemTypeSelect(),

                    Hidden::make('category')
                        ->default('Others'),

                    Hidden::make('weight')
                        ->default(0),

                    Hidden::make('value')
                        ->default(0),

                ])
                ->columns(2),
        ];
    }

    public static function formself(): array
    {
        return [
            Forms\Components\Section::make('')
                ->description('')
                ->schema([
                    // Forms\Components\FileUpload::make('product_image')
                    //     ->image()
                    //     ->columnSpanFull(),

                    Hidden::make('branch_id')
                        ->default(Filament::getTenant()?->id),

                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(self::suggestItemType(...)),

                    self::itemTypeSelect(),

                    // Forms\Components\TextInput::make('sku')
                    //     ->label('SKU')
                    //     ->required()
                    //     ->maxLength(255),

                    Forms\Components\Select::make('category')
                        ->required()
                        ->options([
                            'Vehicles' => 'Vehicles',
                            'Home Appliances' => 'Home Appliances',
                            'Electronic Gadgets' => 'Electronic Gadgets',
                            'Construction/Building Materials' => 'Construction/Building Materials',
                            'Others' => 'Others',
                        ])
                        ->default('Others')
                        ->searchable(),

                    Forms\Components\TextInput::make('weight')
                        ->numeric()
                        ->default(0),

                    Forms\Components\TextInput::make('value')
                        ->label('Shipping charge for one ($)')
                        ->helperText('Fills in the charge when this product is added to a shipment. Not what the goods are worth.')
                        ->required()
                        ->default(0)
                        ->numeric(),

                    // Forms\Components\TextInput::make('branch_id')
                    //     ->required()
                    //     ->maxLength(36),

                ])
                ->columns(2),

            Forms\Components\Section::make('Measured size')
                ->description('Only if this product differs from its item type. Blank uses the size of the type.')
                ->schema([
                    self::sizeInput('length_in', 'Length'),
                    self::sizeInput('width_in', 'Width'),
                    self::sizeInput('height_in', 'Height'),
                ])
                ->columns(3)
                ->collapsible(),
        ];
    }

    private static function sizeInput(string $name, string $label): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make($name)
            ->label($label)
            ->suffix('in')
            ->numeric()
            ->minValue(0.1)
            ->maxValue(9999)
            ->requiredWith(array_values(array_diff(['length_in', 'width_in', 'height_in'], [$name])));
    }

    private static function itemTypeSelect(): Forms\Components\Select
    {
        return Forms\Components\Select::make('item_type_id')
            ->label('Item type')
            ->relationship('itemType', 'name', fn (Builder $query) => $query->orderBy('sort'))
            ->searchable()
            ->preload()
            ->helperText('Gives the product its size, usual value and duty rate. Suggested from the name.');
    }

    private static function suggestItemType(?string $state, Forms\Set $set, Forms\Get $get): void
    {
        if (blank($get('item_type_id')) && filled($state)) {
            $set('item_type_id', ProductTypeMatcher::typeFor($state)?->id);
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('product_image')
                    ->defaultImageUrl(url('/images/no-image.png')),

                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->badge(),

                // Tables\Columns\TextColumn::make('sku')
                //     ->label('SKU')
                //     ->searchable(),

                Tables\Columns\TextColumn::make('category')
                    ->searchable(),

                Tables\Columns\TextColumn::make('weight')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('value')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('itemType.name')
                    ->label('Item type')
                    ->placeholder('Not set')
                    ->sortable(),

                Tables\Columns\TextColumn::make('size')
                    ->label('Size (in)')
                    ->state(function (Product $record): ?string {
                        $size = $record->dimensions();

                        return $size ? implode(' × ', array_map(fn (float $side): string => (string) round($side, 1), $size)) : null;
                    })
                    ->placeholder('—'),

                // TextInputColumn::make('value')
                //     ->numeric()
                //     ->sortable(),

                // Tables\Columns\TextColumn::make('branch_id')
                //     ->searchable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with('itemType'))
            ->filters([
                Tables\Filters\Filter::make('needs_size_review')
                    ->label('Needs size review')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->needsSizeReview()),

                Tables\Filters\SelectFilter::make('item_type_id')
                    ->label('Item type')
                    ->relationship('itemType', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('set_item_type')
                    ->label('Set item type')
                    ->icon('heroicon-o-cube-transparent')
                    ->visible(fn (): bool => auth()->user()?->can('update_product') ?? false)
                    ->form([
                        Forms\Components\Select::make('item_type_id')
                            ->label('Item type')
                            ->options(fn (): array => ItemType::query()->orderBy('sort')->pluck('name', 'id')->all())
                            ->searchable()
                            ->helperText('Leave blank for a mixed bundle that has no single size. It stops being listed for review.'),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        $records->each(fn (Product $product) => $product->update([
                            'item_type_id' => $data['item_type_id'] ?? null,
                            'size_reviewed_at' => now(),
                        ]));

                        Notification::make()->title($records->count().' product(s) updated.')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),

                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
