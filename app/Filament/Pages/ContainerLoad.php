<?php

namespace App\Filament\Pages;

use App\Models\Shipment;
use App\Models\ShipmentContainer;
use App\Services\ContainerLoadService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * Whether a container still has room, from the shipments booked into it, and whether another
 * shipment would fit. Containers are shared between branches: every shipment counts towards the
 * fill, but only this branch's are named.
 */
class ContainerLoad extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $title = 'Container Load';

    protected static ?string $slug = 'container-load';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.container-load';

    #[Url(except: '')]
    public ?string $container = '';

    public ?string $trial = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('view_any_shipment') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(['container' => $this->container, 'trial' => null]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('container')
                    ->label('Container')
                    ->placeholder('Choose a container')
                    ->helperText('Search by container number, shipment reference, tracking number or client.')
                    ->options(fn (): array => $this->containerOptions())
                    ->getSearchResultsUsing(fn (string $search): array => $this->containerOptions($search))
                    ->getOptionLabelUsing(fn (?string $value): ?string => filled($value) ? "CON{$value}" : null)
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (): ?string => $this->trial = null),

                Select::make('trial')
                    ->label('Would this shipment fit too?')
                    ->placeholder('Choose a shipment to test')
                    ->helperText('Only a test: the shipment is not moved.')
                    ->getSearchResultsUsing(fn (string $search): array => $this->trialOptions($search))
                    ->getOptionLabelUsing(fn (?string $value): ?string => ($shipment = $this->trialShipment($value)) ? self::shipmentLabel($shipment) : null)
                    ->searchable()
                    ->live()
                    ->visible(fn (): bool => $this->containerNumber() !== null),
            ])
            ->columns(['default' => 1, 'md' => 2]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('container_details')
                ->label('Size & full mark')
                ->icon('heroicon-o-pencil-square')
                ->modalHeading(fn (): string => 'CON'.$this->containerNumber())
                ->modalWidth('md')
                ->visible(fn (): bool => $this->containerNumber() !== null && (auth()->user()?->can('update_shipment') ?? false))
                ->fillForm(function (): array {
                    $record = ShipmentContainer::query()->where('container_number', $this->containerNumber())->first();

                    return ['container_type' => ContainerLoadService::typeOf($record), 'is_full' => $record?->marked_full_at !== null];
                })
                ->form([
                    Select::make('container_type')
                        ->label('Container size')
                        ->options(collect(config('containers.types'))->map(fn (array $type): string => $type['name'])->all())
                        ->native(false)
                        ->required(),
                    Toggle::make('is_full')
                        ->label('This container is full')
                        ->helperText('Overrides the estimate, for when the warehouse can see there is no room left.'),
                ])
                ->action(function (array $data): void {
                    $number = $this->containerNumber();
                    $container = ShipmentContainer::query()->firstOrNew(['container_number' => $number]);

                    if (! $container->exists) {
                        $reference = Shipment::query()->where('container_number', $number)->whereNotNull('shipping_reference')->value('shipping_reference');
                        $container->container_year = Shipment::parseShippingReference((string) $reference)['year'] ?? null;
                    }

                    $container->container_type = $data['container_type'];
                    $container->marked_full_at = $data['is_full'] ? ($container->marked_full_at ?? now()) : null;
                    $container->save();

                    Notification::make()->title("CON{$number} updated.")->success()->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $number = $this->containerNumber();

        return [
            'number' => $number,
            'branchId' => Filament::getTenant()?->id,
            'load' => $number === null ? null : app(ContainerLoadService::class)->load($number, $this->trialShipment($this->trial)),
        ];
    }

    /**
     * The chosen container, as long as this branch has a shipment in it.
     */
    private function containerNumber(): ?int
    {
        if (! ctype_digit((string) $this->container)) {
            return null;
        }

        return $this->shipments()->where('container_number', $this->container)->exists() ? (int) $this->container : null;
    }

    private function trialShipment(?string $id): ?Shipment
    {
        return blank($id) ? null : $this->outsideContainer()->with('client')->find($id);
    }

    /**
     * @return Builder<Shipment>
     */
    private function shipments(): Builder
    {
        return Shipment::query()->where('branch_id', Filament::getTenant()?->id);
    }

    /**
     * @return Builder<Shipment>
     */
    private function outsideContainer(): Builder
    {
        return $this->shipments()->where(fn (Builder $query) => $query
            ->whereNull('container_number')
            ->orWhere('container_number', '!=', (string) $this->container));
    }

    /**
     * @return array<string, string>
     */
    private function containerOptions(?string $search = null): array
    {
        $number = preg_replace('/^con\s*/i', '', trim((string) $search));

        return $this->shipments()
            ->whereNotNull('container_number')
            ->when(filled($search), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('container_number', $number)
                ->orWhere(fn (Builder $query) => $this->matching($query, $search))))
            ->toBase()
            ->select('container_number')
            ->distinct()
            ->orderByRaw('CAST(container_number AS UNSIGNED) DESC')
            ->limit(50)
            ->pluck('container_number')
            ->mapWithKeys(fn (int|string $number): array => [(string) $number => "CON{$number}"])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function trialOptions(string $search): array
    {
        return $this->outsideContainer()
            ->where(fn (Builder $query) => $this->matching($query, $search))
            ->with('client')
            ->latest()
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (Shipment $shipment): array => [$shipment->id => self::shipmentLabel($shipment)])
            ->all();
    }

    /**
     * @param  Builder<Shipment>  $query
     */
    private function matching(Builder $query, string $search): void
    {
        $like = '%'.trim($search).'%';

        $query->where('shipping_reference', 'like', $like)
            ->orWhere('tracking_number', 'like', $like)
            ->orWhereHas('client', fn (Builder $client) => $client->where('name', 'like', $like));
    }

    public static function shipmentLabel(Shipment $shipment): string
    {
        return implode(' · ', array_filter([$shipment->shipping_reference ?: $shipment->tracking_number, $shipment->client?->name]));
    }
}
