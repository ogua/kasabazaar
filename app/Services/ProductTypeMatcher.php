<?php

namespace App\Services;

use App\Models\ItemType;
use Illuminate\Support\Str;

/**
 * Works out which item type a product is from the name staff typed ("Jasmine rice 25 lbs",
 * "55'' LG", "UhAul wardrope box"). Rules run in order and the first match wins, so the
 * specific ones come first. A name that lists several things, or says nothing about size, is
 * left without a type for staff to look at rather than guessed.
 */
class ProductTypeMatcher
{
    private const VEHICLE_MAKES = 'toyota|honda|hyunda?i|hyndai|kia|nissan|ford|chev(?:y|rolet)|mitsubi?shi|mitsubushi|mercedes|benz|subaru|acura|infinit[iy]|jeep|lexus|mazda|bmw|audi|volkswagen|vw|dodge|gmc';

    private const PICKUPS = 'pick\s?-?up|f-?\s?150|silverado|tacoma|tundra|ranger|hilux';

    private const VANS = 'transit|sienn?a|odyssey|sprinter|minivan|\bvan\b';

    private const SUVS = 'cr-?v|rav\s?4|highlander|explorer|escape|equinox|outlander|tucson|sorento|soreto|seltos|tellurides?|soul|rdx|mdx|pilot|rogue|jeep|santa fe|suv|4runner';

    /**
     * Pattern => item type slug, tried in order after fees, bundles, vehicles, TVs and totes.
     *
     * @var array<string, string>
     */
    private const RULES = [
        // Things whose names contain a word that means something else further down.
        '/\btv\b.*\b(console|stand|wall mount|mount)\b/' => 'tv-stand',
        '/car seats?\b/' => 'car-seat',
        '/car batter/' => 'car-part',
        '/\b(car )?(tires?|tyres?)\b/' => 'tyre',
        '/engine|transmission/' => 'engine',
        '/car parts?|bumper|fender|side step/' => 'car-part',
        '/toy\b|toys\b|children car|play\b|laugh and learn|basketball|volley/' => 'toy',
        '/baby walker/' => 'stroller',
        '/wheel ?chair|walker\b|crutches|commode|shower chair/' => 'mobility-aid',
        '/diaper|pampers|baby wipes|infant premium/' => 'diapers',

        '/tomato(es)?.*paste/' => 'canned-case',
        '/(trash|plastic|garbage) bags?\b/' => 'travel-bag',

        // Appliances
        '/washing machine and dryer/' => '',
        '/power wash|pressure washer/' => 'power-tool',
        '/washing machine|\bwasher\b/' => 'washer',
        '/\bdryer\b|drying machine/' => 'dryer',
        '/deep\s*freeze/' => 'deep-freezer',
        '/mini fridge|small (fridge|freezer|refrig)|table fridge|wine fridge/' => 'fridge-small',
        '/fridge|ref[ir]+d?gerat|refridg|refidger/' => 'fridge',
        '/\bstove\b|gas cooker/' => 'stove',
        '/microwave/' => 'microwave',
        '/air condition/' => 'air-conditioner',
        '/air fr?[iy]e?l?er|air flyer|blender|juicer|rice cooker|pressure cooker|popcorn|kitchen ?aid|food warmer|heater|ice cream machine|chafing/' => 'small-appliance',
        '/vacuum cleaner|sweeper/' => 'vacuum-cleaner',
        '/water dispenser/' => 'fridge-small',
        '/treadmill|exercise machine/' => 'exercise-machine',
        '/lawn ?mower|electric mower/' => 'lawn-mower',
        '/generator|compressor|welding|cutting machine|weeding machine|sewing machine|ryobi/' => 'power-tool',
        '/sound ?bar|speaker/' => 'speaker',
        '/\b(grill)\b/' => 'grill',

        // Furniture and bedding
        '/mattress in|\(in box\)|bed in box|air mattress|folded mattress/' => 'mattress-boxed',
        '/king.*mat+ress/' => 'mattress-king',
        '/queen.*mat+ress/' => 'mattress-queen',
        '/full.*mat+ress/' => 'mattress-full',
        '/(twin|small).*mat+ress|mat+ress small/' => 'mattress-twin',
        '/mat+ress frame/' => 'bed-frame',
        '/mat+ress/' => 'mattress-queen',
        '/living room set|sofa set/' => '',
        '/couch\s?\(?single|rocking sofa chair|rocking chair/' => 'armchair',
        '/couch\s?\(?double|loveseat/' => 'sofa-2-seat',
        '/couch|sofa/' => 'sofa-3-seat',
        '/crib|cradle|bassinet|toddler bed|babies court|baby bed/' => 'crib',
        '/baby (rocker|swing|bounc|chair)|stroller/' => 'stroller',
        '/bed sheets|pillows?\b|comforter|cushion/' => 'bedding',
        '/bedside lamp|\bfan\b|\(fun\)/' => 'small-appliance',
        '/night stand|bedside drawer|\bend table|side wooden table/' => 'side-table',
        '/\bbed\b|headboard|footboard|queen rails/' => 'bed-frame',
        '/dresser|drawers?\b|\bdraw\b|vanity|cabinet/' => 'dresser',
        '/combination desk|round table and seat/' => 'table',
        '/chairs?\b.*fold|fold\w*.*chairs?|plastic chairs?|camp chair|church chair|school chair/' => 'chair-folding',
        '/office.*chair|computer chairs?/' => 'chair-office',
        '/chairs?\b/' => 'chair',
        '/fold\w*.*tables?|flat tables?|plastic (flat )?table|unfolded tables/' => 'table-folding',
        '/cent(er|re) table|coffee table/' => 'coffee-table',
        '/\btables?\b/' => 'table',
        '/ottoman|\bstool\b|foot rest/' => 'side-table',
        '/kitchen mat/' => 'bedding',
        '/carpet|\brug\b/' => 'carpet',
        '/mirr?o[rw]/' => 'mirror',

        // Two wheels
        '/e-?\s?bikes?\b|electric bike/' => 'e-bike',
        '/(children|kids?|baby|small) (bicycles?|bike)/' => 'bicycle-kids',
        '/bicycles?|\bbikes?\b/' => 'bicycle',
        '/scooter/' => 'bicycle-kids',

        // Boxes, by the size written on them
        '/ice\s?chest|iglo+|icloo|cooler/' => 'ice-chest',
        '/(mini|short\w*|small).*ward?rope? box|(mini|short\w*|small).*ward?rob?e? box/' => 'large-box',
        '/ward?rope?|ward?robe?|wardrob|wardrop/' => 'wardrobe-box',
        '/(medium and small|small \/ big|xl box\(2\))/' => '',
        '/x{2,}l.*box/' => 'xxl-box',
        '/(\bx ?l|extra large|x large|\bx l).*box|box.*\(\s?extra large/' => 'xl-box',
        '/\bflat\b.*box|long.*box|thin box/' => 'flat-box',
        '/(large|big|heavy duty|toilet bowl\(large).*box/' => 'large-box',
        '/medium.*box/' => 'medium-box',
        '/(small|mini).*box/' => 'small-box',

        // Barrels, sacks and bags
        '/mini.*barrel/' => 'barrel-small',
        '/barrel|drums\b/' => 'barrel',
        '/suit ?case|luggage|carry[- ]on/' => 'suitcase',
        '/back ?pack/' => 'backpack',
        '/paper towels?|bath(room)? tissue|toilet paper|toi?leit row|paper napkins|kleenex|tissue pack|bounty/' => 'paper-goods',

        // Food and household goods
        '/rice krispies|cereals?|corn flakes|lucky charms|oat ?meal|crackers|cookies?|biscof|chips|nuts\b|spaghetti|honey bunches|popcorn/' => 'dry-food-case',
        '/zero sugar/' => 'drinks-case',
        '/dog chow|\bflour\b|\bsugar\b|fufu/' => 'flour-sugar',
        '/rice\b|basmati|jasmin\b|jasmine|long grain/' => 'rice-25lb',
        '/essence/' => 'canned-case',
        '/body wash|\bsoaps?\b|detergents?|\btide\b|downy|\bdown pro|clorox|bleach|fabuloso|pinesol|cleaner|omo\b|dawn|irish spring|old spices|snuggle|wind fresh|deodorant|olay/' => 'detergent',
        '/peanut\b(?!.*oil)|tomato|evaporated milk|carnation|bouillon|apple sauce|cans?\b.*paste/' => 'canned-case',
        '/oil.*(35|25)\s?(lbs?|pounds?)|frying oil|flying oil/' => 'oil-35lb',
        '/\boils?\b(?!.*paint)/' => 'oil-twin',
        '/ensure|ped[ia]+sure/' => 'nutrition-drink',
        '/ice water|\bwater\b/' => 'water-case',
        '/drinks?\b|\bdrink\(|juice|soda|sprite?\b|coca|pepsi|fanta|canada dry|ginger (ale|beer)|sunkist|snapple|malt\b|wine\b|corona|caprisun|nectar|nector|arizona|beer|cider|starbucks/' => 'drinks-case',
        '/paint(?!ing)/' => 'paint-bucket',

        // Everything else with a recognisable size
        '/toilet bowls?/' => 'toilet-bowl',
        '/bath ?tub|jacuzzi/' => 'bathtub',
        '/ladder/' => 'ladder',
        '/guitar/' => 'guitar',
        '/tiles/' => 'tiles',
        '/pallet/' => 'pallet',
        '/\bdoor\b|sliding window/' => 'door',
        '/buckets?\b|trash can/' => 'bucket',
        '/ironing board|\bbroom\b|\bmops?\b|\bmobs?\b|umbrella/' => 'flat-box',
        '/sacks?\b/' => 'sack',
        '/dufff?le|travel+ing bag|ghana must go/' => 'travel-bag',
        '/\bbags?\b/' => 'travel-bag',
        '/\bbox(es|e)?\b/' => 'box',
    ];

    /**
     * The slug for a product name, or null when the name doesn't settle it.
     */
    public static function match(string $name): ?string
    {
        $text = self::normalise($name);

        if ($text === '') {
            return null;
        }

        if (preg_match('/\b(charges?|fees?|towing|transportation|transpotation)\b|gas purchased/', $text)
            && ! preg_match('/wireless charge/', $text)) {
            return preg_match('/items in the car/', $text) ? null : 'fee';
        }

        if (self::isBundle($text)) {
            return null;
        }

        return self::matchVehicle($text)
            ?? self::matchTelevision($text)
            ?? self::matchTote($text)
            ?? self::matchRice($text)
            ?? self::matchRules($text);
    }

    public static function typeFor(string $name): ?ItemType
    {
        $slug = self::match($name);

        return $slug === null ? null : ItemType::query()->firstWhere('slug', $slug);
    }

    private static function normalise(string $name): string
    {
        // Curly quotes and the replacement character they were often saved as mean inches here.
        $text = preg_replace('/[^\x20-\x7E]+/', '"', $name);

        return trim(preg_replace('/\s+/', ' ', Str::lower((string) $text)));
    }

    /**
     * Several different things sold as one line: no single size would be right.
     */
    private static function isBundle(string $text): bool
    {
        return (bool) preg_match('/^(all |multiple |list of )?items (in|inside|purchased)|^list of items|^things in|items inside|all items|many more|other items|purchase/', $text)
            || (bool) preg_match('/^\d+ (box|boxes|couches|items|umbrellas|mattress|big)\b/', $text)
            || (bool) preg_match('/\(\d+\)? ?(and|,).*(box|tote|\(\d)|;|totes-\d|, .*\btotes?\b.*\d/', $text)
            || preg_match_all('/\(\s?\d+\s?(bags?|boxes)?\s?\)/', $text) > 1;
    }

    private static function matchVehicle(string $text): ?string
    {
        if (preg_match('/\btoy\b|children|seat|batter|tires?|tyres?|engine|\bparts?\b|bumper/', $text)) {
            return null;
        }

        $isVehicle = preg_match('/\b('.self::VEHICLE_MAKES.')\b/', $text)
            || preg_match('/\(\s?car\s?\)|\bcar\s?\(|\bpick up\b|'.self::VANS.'/', $text);

        if (! $isVehicle || preg_match('/outlander.*rice|^items/', $text)) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/'.self::PICKUPS.'/', $text) => 'car-pickup',
            (bool) preg_match('/'.self::VANS.'/', $text) => 'car-van',
            (bool) preg_match('/'.self::SUVS.'/', $text) => 'car-suv',
            default => 'car-sedan',
        };
    }

    private static function matchTelevision(string $text): ?string
    {
        $isTelevision = preg_match('/\btvs?\b|television|insignia|vizio|hisense/', $text)
            || preg_match('/\b(samsung|lg|tcl|philips|onn)\b.*\d{2}|\d{2}.*\b(samsung|lg|tcl)\b|^\d{2}[\'" ]+inch/', $text);

        if (! $isTelevision || preg_match('/console|stand|mount|refrig|sound ?bar/', $text)) {
            return null;
        }

        if (! preg_match('/(?<!\d)(\d{2,3})(?!\d)/', $text, $size) || $size[1] < 19 || $size[1] > 120) {
            return preg_match('/small/', $text) ? 'tv-43' : 'tv-55';
        }

        return match (true) {
            $size[1] < 48 => 'tv-43',
            $size[1] < 60 => 'tv-55',
            $size[1] < 70 => 'tv-65',
            $size[1] < 80 => 'tv-75',
            default => 'tv-85',
        };
    }

    private static function matchTote(string $text): ?string
    {
        if (! preg_match('/\btotes?\b|plastic container|black container|top container/', $text)) {
            return null;
        }

        if (preg_match('/stuck totes|stack together/', $text)) {
            return null;
        }

        // Black-and-yellow totes are the 27-gallon ones sold everywhere.
        $gallons = preg_match('/\b(\d{2,3})\b/', $text, $size) ? (int) $size[1] : 27;

        return match (true) {
            (bool) preg_match('/small/', $text), $gallons < 24 => 'tote-14',
            $gallons < 35 => 'tote-27',
            $gallons < 52 => 'tote-40',
            default => 'tote-70',
        };
    }

    private static function matchRice(string $text): ?string
    {
        return preg_match('/rice|jasmin|long grain/', $text) && ! preg_match('/krispies|cooker/', $text) && preg_match('/\b50/', $text)
            ? 'rice-50lb'
            : null;
    }

    private static function matchRules(string $text): ?string
    {
        foreach (self::RULES as $pattern => $slug) {
            if (preg_match($pattern, $text)) {
                return $slug === '' ? null : $slug;
            }
        }

        return null;
    }
}
