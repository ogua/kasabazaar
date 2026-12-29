<?php

namespace App\Console\Commands;

use App\Models\ItemType;
use App\Models\Product;
use App\Services\ProductTypeMatcher;
use Illuminate\Console\Command;

/**
 * Gives existing catalogue products the item type (and so the size, weight and duty rate)
 * their name points to. Only fills blanks: a type staff picked is never changed.
 */
class SizeProducts extends Command
{
    protected $signature = 'app:size-products {--dry-run : List what would change without saving}';

    protected $description = 'Match products without an item type to one by name, so they have a size and duty rate';

    public function handle(): int
    {
        $types = ItemType::query()->pluck('name', 'slug');

        if ($types->isEmpty()) {
            $this->error('There are no item types yet. Run: php artisan db:seed --class=ItemTypeSeeder');

            return self::FAILURE;
        }

        $typeIds = ItemType::query()->pluck('id', 'slug');
        $dryRun = (bool) $this->option('dry-run');
        $matched = [];
        $unmatched = [];

        Product::query()->whereNull('item_type_id')->orderBy('name')->get()->each(
            function (Product $product) use ($typeIds, $dryRun, &$matched, &$unmatched): void {
                $slug = ProductTypeMatcher::match((string) $product->name);

                if ($slug === null || ! isset($typeIds[$slug])) {
                    $unmatched[] = $product->name;

                    return;
                }

                $matched[$slug][] = $product->name;

                if (! $dryRun) {
                    $product->update(['item_type_id' => $typeIds[$slug]]);
                }
            }
        );

        ksort($matched);
        $this->table(['Item type', 'Products', 'For example'], collect($matched)->map(fn (array $names, string $slug): array => [
            $types[$slug],
            count($names),
            \Illuminate\Support\Str::limit(implode(', ', array_slice($names, 0, 3)), 70),
        ])->values()->all());

        $count = collect($matched)->sum(fn (array $names): int => count($names));
        $this->info(($dryRun ? 'Would size ' : 'Sized ')."{$count} product(s). ".count($unmatched).' need someone to look at them (Products → "Needs size review").');

        foreach ($unmatched as $name) {
            $this->line('  - '.\Illuminate\Support\Str::limit(trim((string) $name), 100), verbosity: 'v');
        }

        return self::SUCCESS;
    }
}
