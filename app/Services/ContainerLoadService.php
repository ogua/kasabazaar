<?php

namespace App\Services;

use App\Models\ItemType;
use App\Models\Shipment;
use App\Models\ShipmentContainer;
use App\Models\ShipmentItem;
use App\Services\Estimator\ContainerFillCalculator;
use Illuminate\Support\Collection;

/**
 * How full one of our own containers is, from the shipments booked into it. A container is
 * shared by every branch, so all of its shipments count whichever branch is asking. Items with
 * no known size are reported, never counted as taking no room.
 */
class ContainerLoadService
{
    public function __construct(private ContainerFillCalculator $calculator) {}

    /**
     * @param  Shipment|null  $extra  a shipment to try in the container without moving it
     * @return array{type: string, fill: array<string, mixed>, status: string, marked_full: bool, pieces: int, unsized_pieces: int, unsized: list<array{product_id: ?string, name: string, qty: int}>, shipments: Collection<int, array{shipment: Shipment, pieces: int, unsized: int, share: float}>, trial: array<string, mixed>|null}
     */
    public function load(int $containerNumber, ?Shipment $extra = null): array
    {
        $container = ShipmentContainer::query()->where('container_number', $containerNumber)->first();
        $type = self::typeOf($container);
        $markedFull = $container?->marked_full_at !== null;

        $shipments = Shipment::query()
            ->where('container_number', $containerNumber)
            ->with(['client', 'items.product.itemType'])
            ->orderBy('total_shipment_sequence')
            ->get();
        $suggestions = ItemType::query()->forWebsite()->where('is_featured', true)->get();

        $lines = $shipments->flatMap(fn (Shipment $shipment): Collection => $this->lines($shipment))->values();
        $current = $this->measure($type, $lines, $suggestions, $markedFull);

        return [
            'type' => $type,
            'marked_full' => $markedFull,
            ...$current,
            'shipments' => $shipments->map(fn (Shipment $shipment): array => $this->share($shipment, $type, $current['fill']['limited_by'])),
            'trial' => $extra === null ? null : $this->trial($extra, $type, $lines, $markedFull),
        ];
    }

    /**
     * Size on record for a container, or the usual one when none (or a withdrawn one) is recorded.
     */
    public static function typeOf(?ShipmentContainer $container): string
    {
        $type = $container?->container_type;

        return $type !== null && config("containers.types.{$type}") !== null ? $type : config('containers.default_type');
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $lines
     * @param  Collection<array-key, ItemType>  $suggestions
     * @return array{fill: array<string, mixed>, status: string, pieces: int, unsized_pieces: int, unsized: list<array{product_id: ?string, name: string, qty: int}>}
     */
    private function measure(string $type, Collection $lines, Collection $suggestions, bool $markedFull): array
    {
        [$sized, $unsized] = $lines->partition(fn (array $line): bool => $line['size'] !== null);
        $fill = $this->calculator->fillType($type, $sized->values(), $suggestions);
        $pieces = (int) $lines->sum('qty');
        $unsizedPieces = (int) $unsized->sum('qty');

        return [
            'fill' => $fill,
            'status' => $this->status($fill['fill'], $pieces, $unsizedPieces, $markedFull),
            'pieces' => $pieces,
            'unsized_pieces' => $unsizedPieces,
            'unsized' => $unsized
                ->groupBy(fn (array $line): string => $line['product_id'] ?? $line['name'])
                ->map(fn (Collection $same): array => ['product_id' => $same->first()['product_id'], 'name' => $same->first()['name'], 'qty' => (int) $same->sum('qty')])
                ->sortByDesc('qty')
                ->values()
                ->all(),
        ];
    }

    /**
     * empty, unknown, space, nearly_full or full. Measured items that already fill the container
     * settle it, however many others have no size.
     */
    private function status(float $fill, int $pieces, int $unsizedPieces, bool $markedFull): string
    {
        return match (true) {
            $markedFull, $fill >= 100 => 'full',
            $pieces === 0 => 'empty',
            $unsizedPieces / $pieces * 100 > config('containers.max_unsized_percent') => 'unknown',
            $fill >= config('containers.nearly_full_percent') => 'nearly_full',
            default => 'space',
        };
    }

    /**
     * What one shipment takes of whichever limit (space, weight or floor) fills the container
     * first, so the shares add up to the container's own fill.
     *
     * @return array{shipment: Shipment, pieces: int, unsized: int, share: float}
     */
    private function share(Shipment $shipment, string $type, string $limitedBy): array
    {
        $lines = $this->lines($shipment);
        $sized = $lines->whereNotNull('size')->values();

        return [
            'shipment' => $shipment,
            'pieces' => (int) $lines->sum('qty'),
            'unsized' => (int) $lines->whereNull('size')->sum('qty'),
            'share' => $this->calculator->fillType($type, $sized, collect())['percents'][$limitedBy],
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $lines  already in the container
     * @return array{shipment: Shipment, fill: float, unsized: int, pieces: int, does_not_fit: list<string>, verdict: string}
     */
    private function trial(Shipment $extra, string $type, Collection $lines, bool $markedFull): array
    {
        $added = $this->lines($extra->loadMissing(['client', 'items.product.itemType']));
        $after = $this->measure($type, $lines->concat($added)->values(), collect(), $markedFull);
        $blocked = $this->calculator->fillType($type, $added->whereNotNull('size')->values(), collect())['does_not_fit'];
        $unsized = (int) $added->whereNull('size')->sum('qty');

        return [
            'shipment' => $extra,
            'fill' => $after['fill']['fill'],
            'pieces' => (int) $added->sum('qty'),
            'unsized' => $unsized,
            'does_not_fit' => $blocked,
            'verdict' => match (true) {
                $markedFull, $blocked !== [], $after['fill']['fill'] > 100 => 'no',
                $added->isEmpty(), $unsized > 0, $after['status'] === 'unknown' => 'unknown',
                default => 'yes',
            },
        ];
    }

    /**
     * A shipment's goods as the calculator reads them. Fees are left out; `size` is null when
     * neither the product nor its item type has one.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function lines(Shipment $shipment): Collection
    {
        return $shipment->items
            ->reject(fn (ShipmentItem $item): bool => $item->product?->itemType?->is_goods === false)
            ->map(function (ShipmentItem $item): array {
                $product = $item->product;
                $type = $product?->itemType;
                $size = $this->size($item);
                $qty = max((int) $item->quantity, 0);

                return [
                    'product_id' => $product?->id,
                    'name' => $product->name ?? 'Item without a product',
                    'qty' => $qty,
                    'size' => $size,
                    'weight_lb' => (float) ($type?->weight_lb ?? 0) * $qty,
                    'cubic_feet' => $size === null ? 0.0 : array_product($size) / ItemType::CUBIC_INCHES_PER_CUBIC_FOOT * $qty,
                    'stackable' => $type->stackable ?? true,
                    'is_vehicle' => $item->is_vehicle || ($type->is_vehicle ?? false),
                ];
            })
            ->values()
            ->toBase();
    }

    /**
     * An item booked as a vehicle under a product that is not one (a box, say) has no usable
     * size unless staff measured that product.
     *
     * @return array{0: float, 1: float, 2: float}|null
     */
    private function size(ShipmentItem $item): ?array
    {
        $product = $item->product;

        if ($product === null || ($item->is_vehicle && ! $product->itemType?->is_vehicle && ! $product->length_in)) {
            return null;
        }

        $size = $product->dimensions();

        return $size === null ? null : array_values($size);
    }
}
