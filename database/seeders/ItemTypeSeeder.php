<?php

namespace Database\Seeders;

use App\Models\ItemType;
use Illuminate\Database\Seeder;

/**
 * The starting catalogue of item types. Sizes are the outer sizes of the common US products;
 * guide prices are the median charge per unit on our own past shipments; goods values are
 * modest used-household figures, applied only when a customer declares nothing.
 *
 * Safe to re-run: it adds types that are missing and never touches one already there, so
 * staff edits always stand.
 */
class ItemTypeSeeder extends Seeder
{
    /**
     * slug => [name, group, icon, [length, width, height] in, weight lb, price $, goods value $, duty %, flags]
     *
     * Flags: featured (homepage picks), hidden (not on the website), fragile (nothing on top),
     * vehicle.
     *
     * @var array<string, array<int, mixed>>
     */
    private const TYPES = [
        // Boxes, totes & barrels
        'small-box' => ['Small box', 'boxes', 'fa-box', [16, 12, 12], 30, 20, 50, 20, ''],
        'medium-box' => ['Medium box', 'boxes', 'fa-box', [18, 18, 16], 40, 80, 100, 20, ''],
        'large-box' => ['Large box', 'boxes', 'fa-box', [18, 18, 24], 50, 150, 150, 20, 'featured'],
        'xl-box' => ['Extra large box', 'boxes', 'fa-box', [24, 20, 24], 65, 200, 200, 20, ''],
        'xxl-box' => ['XXL box', 'boxes', 'fa-box', [30, 24, 30], 90, 330, 300, 20, ''],
        'wardrobe-box' => ['Wardrobe box', 'boxes', 'fa-box-archive', [24, 24, 40], 90, 250, 250, 20, 'featured'],
        'flat-box' => ['Flat or long box', 'boxes', 'fa-box', [48, 8, 30], 35, 80, 100, 20, ''],
        'box' => ['Box, size not given', 'boxes', 'fa-box', [18, 18, 16], 40, 60, 100, 20, 'hidden'],
        'tote-14' => ['Small tote (12–18 gallon)', 'boxes', 'fa-box-open', [24, 16, 13], 35, 50, 80, 20, ''],
        'tote-27' => ['27-gallon tote (black & yellow)', 'boxes', 'fa-box-open', [30, 20, 15], 60, 85, 120, 20, 'featured'],
        'tote-40' => ['40–50 gallon tote', 'boxes', 'fa-box-open', [36, 21, 18], 80, 140, 180, 20, ''],
        'tote-70' => ['Oversized tote (55+ gallon)', 'boxes', 'fa-box-open', [45, 21, 23], 110, 300, 250, 20, ''],
        'barrel-small' => ['Small barrel (30 gallon)', 'boxes', 'fa-drum', [19, 19, 29], 120, 100, 150, 20, ''],
        'barrel' => ['Barrel (55 gallon)', 'boxes', 'fa-drum', [24, 24, 35], 250, 220, 250, 20, 'featured'],
        'barrel-77' => ['Jumbo barrel (77 gallon)', 'boxes', 'fa-drum', [24, 24, 44], 320, null, 320, 20, ''],
        'sack' => ['Large packed sack', 'boxes', 'fa-sack-xmark', [32, 24, 20], 70, 100, 120, 20, ''],
        'suitcase' => ['Suitcase', 'boxes', 'fa-suitcase-rolling', [30, 20, 13], 50, 80, 120, 20, ''],
        'travel-bag' => ['Duffle or travelling bag', 'boxes', 'fa-bag-shopping', [30, 16, 14], 40, 60, 80, 20, ''],
        'backpack' => ['Backpack', 'boxes', 'fa-bag-shopping', [20, 13, 9], 15, 25, 40, 20, ''],
        'ice-chest' => ['Ice chest / cooler', 'boxes', 'fa-snowflake', [32, 18, 18], 45, 65, 60, 20, ''],
        'bucket' => ['Bucket or trash can', 'boxes', 'fa-trash-can', [16, 16, 22], 10, 30, 20, 20, ''],

        // Food & groceries
        'rice-25lb' => ['Bag of rice, 25 lb', 'food', 'fa-bowl-rice', [20, 13, 4], 25, 7, 20, 20, 'featured'],
        'rice-50lb' => ['Bag of rice, 50 lb', 'food', 'fa-bowl-rice', [26, 16, 5], 50, 12, 38, 20, ''],
        'flour-sugar' => ['Flour, sugar or dry goods bag', 'food', 'fa-wheat-awn', [20, 13, 5], 25, 14, 20, 20, ''],
        'oil-twin' => ['Cooking oil, twin pack', 'food', 'fa-bottle-droplet', [12, 7, 13], 17, 12, 22, 20, ''],
        'oil-35lb' => ['Frying oil, 35 lb', 'food', 'fa-bottle-droplet', [10, 10, 15], 36, 20, 40, 20, ''],
        'canned-case' => ['Case of canned food', 'food', 'fa-jar', [14, 10, 6], 14, 5, 15, 20, ''],
        'dry-food-case' => ['Cereal, biscuits or pasta (case)', 'food', 'fa-cookie-bite', [16, 10, 11], 8, 5, 15, 20, ''],
        'drinks-case' => ['Case of drinks', 'food', 'fa-bottle-water', [16, 11, 6], 22, 6, 15, 20, ''],
        'water-case' => ['Case of water', 'food', 'fa-bottle-water', [16, 11, 9], 42, 7, 6, 20, ''],
        'nutrition-drink' => ['Ensure / PediaSure (case)', 'food', 'fa-bottle-water', [13, 9, 7], 16, 6, 40, 20, ''],
        'detergent' => ['Detergent, soap or bleach', 'food', 'fa-pump-soap', [13, 8, 13], 22, 7, 20, 20, ''],
        'paper-goods' => ['Toilet paper or paper towels', 'food', 'fa-toilet-paper', [24, 16, 16], 10, 15, 25, 20, ''],
        'diapers' => ['Box of diapers', 'food', 'fa-baby', [20, 12, 15], 14, 16, 40, 20, ''],

        // TVs & electronics
        'tv-43' => ['TV up to 43"', 'electronics', 'fa-tv', [43, 6, 27], 25, 60, 120, 20, 'fragile'],
        'tv-55' => ['TV 50–58"', 'electronics', 'fa-tv', [54, 8, 33], 45, 200, 220, 20, 'featured,fragile'],
        'tv-65' => ['TV 65"', 'electronics', 'fa-tv', [63, 8, 39], 65, 250, 350, 20, 'fragile'],
        'tv-75' => ['TV 70–77"', 'electronics', 'fa-tv', [73, 9, 44], 95, 350, 500, 20, 'fragile'],
        'tv-85' => ['TV 85" and larger', 'electronics', 'fa-tv', [83, 10, 49], 130, 350, 800, 20, 'fragile'],
        'speaker' => ['Speaker or sound bar', 'electronics', 'fa-volume-high', [40, 14, 16], 35, 150, 120, 20, ''],

        // Appliances
        'fridge' => ['Refrigerator, full size', 'appliances', 'fa-snowflake', [36, 34, 70], 280, 350, 500, 20, 'fragile'],
        'fridge-small' => ['Mini fridge or water dispenser', 'appliances', 'fa-snowflake', [20, 20, 34], 60, 100, 100, 20, 'fragile'],
        'deep-freezer' => ['Deep freezer', 'appliances', 'fa-snowflake', [42, 25, 35], 110, 250, 250, 20, 'fragile'],
        'washer' => ['Washing machine', 'appliances', 'fa-soap', [27, 30, 39], 170, 250, 250, 20, ''],
        'dryer' => ['Dryer', 'appliances', 'fa-wind', [27, 30, 39], 130, 250, 220, 20, ''],
        'stove' => ['Stove / gas cooker', 'appliances', 'fa-fire-burner', [30, 28, 47], 170, 250, 250, 20, 'fragile'],
        'microwave' => ['Microwave', 'appliances', 'fa-kitchen-set', [24, 19, 15], 38, 50, 60, 20, ''],
        'small-appliance' => ['Small kitchen appliance', 'appliances', 'fa-blender', [16, 14, 14], 15, 25, 40, 20, ''],
        'air-conditioner' => ['Air conditioner', 'appliances', 'fa-fan', [20, 18, 32], 75, 100, 200, 20, ''],
        'vacuum-cleaner' => ['Vacuum cleaner', 'appliances', 'fa-broom', [16, 13, 32], 20, 40, 60, 20, ''],
        'power-tool' => ['Generator, pressure washer or machine', 'appliances', 'fa-screwdriver-wrench', [27, 24, 25], 110, 100, 300, 10, ''],
        'lawn-mower' => ['Lawn mower', 'appliances', 'fa-seedling', [40, 23, 20], 75, 100, 150, 10, ''],
        'grill' => ['Grill', 'appliances', 'fa-fire-burner', [48, 24, 45], 90, 150, 150, 20, ''],
        'exercise-machine' => ['Treadmill or exercise machine', 'appliances', 'fa-dumbbell', [70, 32, 14], 200, 150, 300, 20, ''],

        // Furniture & bedding
        'mattress-twin' => ['Mattress, twin', 'furniture', 'fa-bed', [75, 39, 10], 45, 100, 100, 20, ''],
        'mattress-full' => ['Mattress, full', 'furniture', 'fa-bed', [75, 54, 11], 60, 150, 130, 20, ''],
        'mattress-queen' => ['Mattress, queen', 'furniture', 'fa-bed', [80, 60, 11], 75, 150, 180, 20, ''],
        'mattress-king' => ['Mattress, king', 'furniture', 'fa-bed', [80, 76, 11], 95, 200, 220, 20, ''],
        'mattress-boxed' => ['Mattress rolled in a box', 'furniture', 'fa-bed', [42, 18, 18], 70, 100, 180, 20, ''],
        'bed-frame' => ['Bed frame (taken apart)', 'furniture', 'fa-bed', [80, 14, 40], 110, 150, 180, 20, ''],
        'sofa-3-seat' => ['Sofa, 3-seat', 'furniture', 'fa-couch', [84, 38, 36], 130, 300, 300, 20, 'fragile'],
        'sofa-2-seat' => ['Loveseat, 2-seat', 'furniture', 'fa-couch', [60, 38, 36], 95, 220, 220, 20, 'fragile'],
        'armchair' => ['Armchair or recliner', 'furniture', 'fa-couch', [36, 36, 38], 70, 100, 130, 20, 'fragile'],
        'table' => ['Dining table', 'furniture', 'fa-table', [60, 36, 30], 90, 100, 150, 20, ''],
        'coffee-table' => ['Coffee or centre table', 'furniture', 'fa-table', [48, 24, 18], 45, 80, 80, 20, ''],
        'side-table' => ['Nightstand, stool or side table', 'furniture', 'fa-table', [22, 18, 24], 30, 40, 50, 20, ''],
        'table-folding' => ['Folding table', 'furniture', 'fa-table', [37, 30, 4], 30, 40, 40, 20, ''],
        'chair' => ['Dining chair', 'furniture', 'fa-chair', [20, 20, 38], 18, 20, 30, 20, ''],
        'chair-folding' => ['Folding or stacking chair', 'furniture', 'fa-chair', [38, 19, 5], 11, 10, 15, 20, ''],
        'chair-office' => ['Office chair', 'furniture', 'fa-chair', [26, 26, 40], 38, 25, 60, 20, ''],
        'dresser' => ['Dresser or cabinet', 'furniture', 'fa-table-cells-large', [58, 18, 34], 140, 150, 150, 20, ''],
        'tv-stand' => ['TV stand', 'furniture', 'fa-table-cells-large', [60, 17, 24], 80, 100, 90, 20, ''],
        'carpet' => ['Carpet or rug (rolled)', 'furniture', 'fa-scroll', [96, 10, 10], 40, 75, 80, 20, ''],
        'mirror' => ['Mirror', 'furniture', 'fa-square', [60, 5, 30], 40, 100, 60, 20, 'fragile'],
        'bedding' => ['Comforter, pillows or mats', 'furniture', 'fa-bed', [24, 18, 12], 9, 20, 40, 20, ''],
        'crib' => ['Baby crib', 'furniture', 'fa-baby', [54, 30, 9], 60, 60, 80, 20, ''],

        // Vehicles & parts
        'car-sedan' => ['Car / sedan', 'vehicles', 'fa-car-side', [183, 71, 57], 3100, 1500, 9000, 10, 'vehicle'],
        'car-suv' => ['SUV / crossover', 'vehicles', 'fa-car-side', [183, 73, 67], 3800, 1800, 13000, 10, 'vehicle'],
        'car-pickup' => ['Pickup truck', 'vehicles', 'fa-truck-pickup', [232, 80, 77], 4900, 2200, 20000, 10, 'vehicle'],
        'car-van' => ['Van / minivan', 'vehicles', 'fa-van-shuttle', [204, 79, 71], 4600, 2500, 14000, 10, 'vehicle'],
        'tyre' => ['Car tyre', 'vehicles', 'fa-circle-dot', [27, 27, 9], 26, 17, 40, 10, ''],
        'engine' => ['Engine or gearbox', 'vehicles', 'fa-gears', [40, 30, 32], 420, 500, 700, 10, ''],
        'car-part' => ['Car part or battery', 'vehicles', 'fa-gear', [24, 14, 12], 40, 30, 80, 10, ''],

        // Other items
        'bicycle' => ['Bicycle, adult', 'other', 'fa-bicycle', [68, 10, 40], 32, 50, 100, 20, ''],
        'bicycle-kids' => ['Bicycle or scooter, child', 'other', 'fa-bicycle', [44, 9, 26], 20, 50, 50, 20, ''],
        'e-bike' => ['Electric bike', 'other', 'fa-bicycle', [68, 12, 42], 65, 100, 400, 20, ''],
        'stroller' => ['Stroller, swing or baby gear', 'other', 'fa-baby-carriage', [34, 20, 14], 22, 25, 60, 20, ''],
        'car-seat' => ['Child car seat', 'other', 'fa-baby', [20, 18, 26], 16, 25, 60, 20, ''],
        'toy' => ['Toy or game', 'other', 'fa-puzzle-piece', [20, 14, 12], 9, 15, 30, 20, ''],
        'mobility-aid' => ['Wheelchair, walker or commode', 'other', 'fa-wheelchair', [32, 12, 36], 35, 40, 100, 0, ''],
        'toilet-bowl' => ['Toilet', 'other', 'fa-toilet', [29, 18, 30], 95, 120, 130, 20, 'fragile'],
        'bathtub' => ['Bathtub', 'other', 'fa-bath', [60, 32, 22], 90, 250, 300, 20, ''],
        'door' => ['Door or window', 'other', 'fa-door-closed', [80, 36, 4], 60, 60, 120, 20, 'fragile'],
        'ladder' => ['Ladder', 'other', 'fa-stairs', [72, 18, 7], 32, 60, 100, 20, ''],
        'guitar' => ['Guitar in a case', 'other', 'fa-guitar', [44, 17, 6], 16, 30, 120, 20, ''],
        'paint-bucket' => ['Paint, 5-gallon bucket', 'other', 'fa-fill-drip', [12, 12, 15], 60, 20, 90, 20, ''],
        'tiles' => ['Box of tiles', 'other', 'fa-table-cells', [24, 13, 4], 50, null, 30, 20, ''],
        'pallet' => ['Loaded pallet', 'other', 'fa-pallet', [48, 40, 60], 900, 750, 1000, 20, ''],
    ];

    public function run(): void
    {
        $sort = 0;

        foreach (self::TYPES as $slug => [$name, $group, $icon, $size, $weight, $price, $value, $duty, $flags]) {
            $flags = explode(',', $flags);

            ItemType::query()->firstOrCreate(['slug' => $slug], [
                'name' => $name,
                'group' => $group,
                'icon' => $icon,
                'length_in' => $size[0],
                'width_in' => $size[1],
                'height_in' => $size[2],
                'weight_lb' => $weight,
                'price_usd' => $price,
                'typical_value_usd' => $value,
                'duty_percent' => $duty,
                'stackable' => ! in_array('fragile', $flags, true) && ! in_array('vehicle', $flags, true),
                'is_vehicle' => in_array('vehicle', $flags, true),
                'is_featured' => in_array('featured', $flags, true),
                'show_on_website' => ! in_array('hidden', $flags, true),
                'sort' => $sort += 10,
            ]);
        }

        ItemType::query()->firstOrCreate(['slug' => 'fee'], [
            'name' => 'Fee or handling charge (not an item)',
            'group' => 'other',
            'icon' => 'fa-receipt',
            'typical_value_usd' => null,
            'duty_percent' => 0,
            'stackable' => false,
            'is_goods' => false,
            'show_on_website' => false,
            'sort' => $sort + 10,
        ]);
    }
}
