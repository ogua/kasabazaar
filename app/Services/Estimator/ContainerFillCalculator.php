<?php

namespace App\Services\Estimator;

use App\Models\ItemType;
use Illuminate\Support\Collection;

/**
 * How much of a sea container a list of items takes. Three things can fill one first: space
 * (with an allowance for gaps), weight, or floor area, because fridges, televisions and
 * vehicles cannot be stacked. The fill is whichever is highest.
 */
class ContainerFillCalculator
{
    /**
     * @param  Collection<int, array<string, mixed>>  $lines  from ShippingEstimator
     * @param  Collection<string, ItemType>  $suggestions  types to test the leftover space with
     * @return array{containers: array<string, array<string, mixed>>, advice: array{container: ?string, title: string, text: string}}
     */
    public function fill(Collection $lines, Collection $suggestions): array
    {
        $containers = collect(config('containers.types'))
            ->map(fn (array $container): array => $this->fillOne($container, $lines, $suggestions))
            ->all();

        return ['containers' => $containers, 'advice' => $this->advice($containers)];
    }

    /**
     * The same figures for one container size.
     *
     * @param  string  $type  key in config('containers.types')
     * @param  Collection<int, array<string, mixed>>  $lines
     * @param  Collection<array-key, ItemType>  $suggestions
     * @return array<string, mixed>
     */
    public function fillType(string $type, Collection $lines, Collection $suggestions): array
    {
        return $this->fillOne(config("containers.types.{$type}"), $lines, $suggestions);
    }

    /**
     * @param  array<string, mixed>  $container
     * @param  Collection<int, array<string, mixed>>  $lines
     * @param  Collection<array-key, ItemType>  $suggestions
     * @return array<string, mixed>
     */
    private function fillOne(array $container, Collection $lines, Collection $suggestions): array
    {
        $used = [
            'space' => $lines->sum('cubic_feet'),
            'weight' => $lines->sum('weight_lb'),
            'floor' => $lines->sum(fn (array $line): float => $line['qty'] * $this->floorArea($line['size'], $line['stackable'], $line['is_vehicle'], $container)),
        ];
        $limits = [
            'space' => $this->cubicFeet($container) * config('containers.packing_efficiency'),
            'weight' => $container['max_weight_lb'],
            'floor' => $container['length_in'] * $container['width_in'],
        ];
        $percents = collect($used)->map(fn (float $amount, string $key): float => round($amount / $limits[$key] * 100, 1));
        $fill = $percents->max();
        $blocked = $lines->reject(fn (array $line): bool => $this->fitsThroughDoor($line['size'], $line['is_vehicle'], $container))->pluck('name')->unique()->values();

        return [
            'name' => $container['name'],
            'inside' => [$container['length_in'], $container['width_in'], $container['height_in']],
            'capacity_cubic_feet' => round($limits['space']),
            'max_weight_lb' => $container['max_weight_lb'],
            'fill' => $fill,
            'percents' => $percents->all(),
            'limited_by' => $percents->search($fill),
            'does_not_fit' => $blocked->all(),
            'fits' => $fill <= 100 && $blocked->isEmpty(),
            'needed' => max(1, (int) ceil($fill / 100)),
            'room_for' => $fill >= 100 ? [] : $suggestions
                ->map(fn (ItemType $type): array => ['name' => $type->name, 'icon' => $type->icon ?: 'fa-box', 'count' => $this->roomFor($type, $container, $used, $limits)])
                ->filter(fn (array $room): bool => $room['count'] > 0)
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $container
     * @param  array<string, float>  $used
     * @param  array<string, float>  $limits
     */
    private function roomFor(ItemType $type, array $container, array $used, array $limits): int
    {
        $each = [
            'space' => $type->cubicFeet(),
            'weight' => (float) $type->weight_lb,
            'floor' => $this->floorArea([$type->length_in, $type->width_in, $type->height_in], $type->stackable, $type->is_vehicle, $container),
        ];

        return (int) collect($each)
            ->filter(fn (float $amount): bool => $amount > 0)
            ->map(fn (float $amount, string $key): float => floor(max($limits[$key] - $used[$key], 0) / $amount))
            ->min();
    }

    /**
     * Floor an item takes for itself. A vehicle takes the full width of the container.
     *
     * @param  array{0: float, 1: float, 2: float}  $size
     * @param  array<string, mixed>  $container
     */
    private function floorArea(array $size, bool $stackable, bool $isVehicle, array $container): float
    {
        return match (true) {
            $isVehicle => ($size[0] + config('containers.vehicle_gap_in')) * $container['width_in'],
            $stackable => 0.0,
            default => $size[0] * $size[1],
        };
    }

    /**
     * Whether an item goes through the door and lies inside: a vehicle as it stands, anything
     * else turned whichever way is smallest.
     *
     * @param  array{0: float, 1: float, 2: float}  $size
     * @param  array<string, mixed>  $container
     */
    private function fitsThroughDoor(array $size, bool $isVehicle, array $container): bool
    {
        $door = [$container['door_width_in'], $container['door_height_in']];

        if ($isVehicle) {
            return $size[0] <= $container['length_in'] && $size[1] <= $door[0] && $size[2] <= $door[1];
        }

        sort($size);

        return $size[0] <= min($door) && $size[1] <= max($door) && $size[2] <= $container['length_in'];
    }

    /**
     * @param  array<string, mixed>  $container
     */
    private function cubicFeet(array $container): float
    {
        return $container['length_in'] * $container['width_in'] * $container['height_in'] / ItemType::CUBIC_INCHES_PER_CUBIC_FOOT;
    }

    /**
     * @param  array<string, array<string, mixed>>  $containers
     * @return array{container: ?string, title: string, text: string}
     */
    private function advice(array $containers): array
    {
        $smallest = array_key_first($containers);
        $largest = array_key_last($containers);
        $best = collect($containers)->filter(fn (array $container): bool => $container['fits'])->keys()->first();

        if ($containers[$largest]['does_not_fit'] !== []) {
            return [
                'container' => null,
                'title' => 'Some items need a special arrangement',
                'text' => implode(', ', $containers[$largest]['does_not_fit']).' will not go through the door of a standard container. Send us the list and we will suggest another way.',
            ];
        }

        if ($best === null) {
            return [
                'container' => $largest,
                'title' => "You need about {$containers[$largest]['needed']} containers",
                'text' => 'Your list is more than one container holds. Send it to us and we will plan the loading with you.',
            ];
        }

        if ($best === $smallest && $containers[$smallest]['fill'] < config('containers.shared_below_percent')) {
            return [
                'container' => $smallest,
                'title' => 'Shared container space suits you',
                'text' => 'You pay only for the items you send. Your cargo travels in a container with other customers\' goods.',
            ];
        }

        return [
            'container' => $best,
            'title' => "Ask us about a full {$containers[$best]['name']}",
            'text' => "Your items fill about {$containers[$best]['fill']}% of it. Having a container to yourself may cost less than paying item by item.",
        ];
    }
}
