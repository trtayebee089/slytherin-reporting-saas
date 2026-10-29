<?php

namespace Database\Seeders\Demo;

/**
 * Fictional demo clients and catalogs (the same brands as the Nuxt mock server).
 */
final class DemoClients
{
    /** Price level in local currency relative to the US price */
    public const PRICE_LEVEL = ['US' => 1, 'UK' => 0.86, 'CA' => 1.33, 'AU' => 1.52];

    /** Demand relative to the US */
    public const MARKET_SCALE = ['US' => 1, 'UK' => 0.34, 'CA' => 0.24, 'AU' => 0.17];

    public const CPC_LEVEL = ['US' => 1.18, 'UK' => 0.82, 'CA' => 1.02, 'AU' => 0.94];

    public const TASKS = [
        'Write US sales note for Thursday review',
        'Update TACoS commentary (CA)',
        'Pull top movers for UK',
        'Confirm restock ETA for hero kit (UK)',
        'Negate wasted search terms (US)',
        'Prepare Q4 coupon calendar (AU)',
        'Review buy box hijacker case (AU)',
        'Refresh main image test results',
        'Reconcile last month P&L with finance',
        'Upload renewed hazmat SDS',
        'Draft monthly review for client',
        'Check late shipment root cause (CA)',
        'Launch plan: day-45 review for the newest ASIN',
        'Set Black Friday budgets per marketplace',
    ];

    public const NOTES = [
        'US' => 'Watch the hero kit SDS renewal. Coupon test ends at month end.',
        'UK' => 'Restock landed; rank is recovering. Do not raise bids until cover is above 21 days.',
        'CA' => 'Construction adhesive campaign overspent; bids cut 25%. Late shipment rate needs a carrier review.',
        'AU' => 'Possible hijacker on wood glue reported to Brand Registry. Monitor the buy box daily.',
    ];

    private static function family(string $name, string $short, string $category, string $bsr, float $price, float $demand, array $keywords, array $variations): array
    {
        return compact('name', 'short', 'category', 'bsr', 'price', 'demand', 'keywords', 'variations');
    }

    public static function definitions(): array
    {
        $f = [self::class, 'family'];

        return [
            [
                'slug' => 'wavesrx', 'name' => 'Waves RX', 'brand' => 'Waves RX', 'timezone' => 'America/New_York',
                'marketplaces' => ['US', 'UK', 'CA', 'AU'], 'scale' => 1,
                'families' => [
                    $f('Crystal Clear Epoxy Resin Kit', 'Clear Epoxy Kit', 'resin', 'Epoxy Adhesives', 24.99, 1, ['epoxy resin', 'clear epoxy resin kit', 'epoxy resin for wood', 'art resin'], ['16 oz', '32 oz', '1 Gallon', '2 Gallon']),
                    $f('Deep Pour Epoxy Resin', 'Deep Pour Epoxy', 'resin', 'Epoxy Adhesives', 109.99, 0.35, ['deep pour epoxy', 'river table epoxy', 'casting resin'], ['1.5 Gallon', '3 Gallon']),
                    $f('5-Minute Quick Set Epoxy', 'Quick Set Epoxy', 'adhesive', 'Epoxy Adhesives', 8.99, 0.8, ['5 minute epoxy', 'quick set epoxy', 'epoxy glue'], ['1 oz Tube', '4.5 oz Syringe 2-Pack']),
                    $f('Marine Grade Epoxy', 'Marine Epoxy', 'resin', 'Epoxy Adhesives', 39.99, 0.3, ['marine epoxy', 'boat epoxy', 'waterproof epoxy'], ['1 Quart', '1 Gallon']),
                    $f('Industrial Super Glue', 'Super Glue', 'adhesive', 'Super Glue', 9.99, 0.9, ['super glue', 'cyanoacrylate glue', 'ca glue'], ['20 g', '50 g', '20 g 3-Pack']),
                    $f('Heavy Duty Construction Adhesive', 'Construction Adhesive', 'adhesive', 'Construction Adhesives', 7.49, 0.45, ['construction adhesive', 'heavy duty glue', 'subfloor adhesive'], ['10 oz Cartridge', '28 oz Cartridge', '10 oz 12-Pack']),
                    $f('Wood Glue Pro', 'Wood Glue', 'adhesive', 'Wood Glue', 6.99, 0.55, ['wood glue', 'carpenters glue', 'waterproof wood glue'], ['8 oz', '16 oz', '1 Gallon']),
                    $f('Epoxy Pigment Powder Set', 'Pigment Powder', 'pigment', 'Resin Pigments', 15.99, 0.6, ['mica powder', 'epoxy pigment', 'resin colorant'], ['15 Colors', '24 Colors', 'Metallic 12 Colors']),
                    $f('Silicone Resin Mold Kit', 'Resin Molds', 'mold', 'Casting Molds', 19.99, 0.5, ['silicone resin molds', 'coaster molds', 'resin tray mold'], ['Coaster Set', 'Tray Set', 'River Table Mold']),
                    $f('Hot Glue Gun Kit', 'Glue Gun', 'tool', 'Hot Glue Guns', 14.99, 0.7, ['hot glue gun', 'glue gun kit', 'cordless glue gun'], ['Mini 20W', 'Full Size 100W', 'Cordless', 'Glue Sticks 100-Pack']),
                    $f('Resin Mixing Tools Kit', 'Mixing Tools', 'tool', 'Craft Tools', 12.99, 0.55, ['resin mixing cups', 'epoxy mixing sticks', 'resin tools kit'], ['Mixing Cups 100-Pack', 'Stir Sticks & Spreaders', 'Butane Torch']),
                    $f('Two-Part Epoxy Putty', 'Epoxy Putty', 'adhesive', 'Epoxy Adhesives', 9.49, 0.35, ['epoxy putty', 'plumbing putty', 'putty stick'], ['4 oz Stick', '4 oz 2-Pack']),
                    $f('Dripless Caulk Gun', 'Caulk Gun', 'tool', 'Caulking Guns', 16.99, 0.3, ['caulk gun', 'dripless caulking gun', 'heavy duty caulk gun'], ['Standard 10:1', 'Heavy Duty 18:1']),
                    $f('UV Resin Kit', 'UV Resin', 'resin', 'Epoxy Adhesives', 21.99, 0.5, ['uv resin', 'uv resin kit with lamp', 'jewelry resin'], ['100 g + UV Lamp', '200 g Refill']),
                    $f('Resin Heat Gun 350W', 'Heat Gun', 'tool', 'Heat Guns', 22.99, 0.35, ['heat gun for resin', 'embossing heat gun', 'mini heat gun'], []),
                    $f('Nitrile Gloves 100-Pack', 'Nitrile Gloves', 'tool', 'Disposable Gloves', 13.99, 0.4, ['nitrile gloves', 'disposable gloves', 'black nitrile gloves'], []),
                ],
            ],
            [
                'slug' => 'northwind', 'name' => 'Northwind Home', 'brand' => 'Northwind', 'timezone' => 'America/Toronto',
                'marketplaces' => ['US', 'CA'], 'scale' => 0.6,
                'families' => [
                    $f('Bamboo Drawer Organizer', 'Drawer Organizer', 'home', 'Drawer Organizers', 26.99, 1, ['drawer organizer', 'bamboo organizer', 'kitchen drawer organizer'], ['Small', 'Large', 'Expandable']),
                    $f('Linen Storage Basket', 'Storage Basket', 'home', 'Storage Baskets', 21.99, 0.8, ['storage basket', 'linen basket', 'closet storage bins'], ['Set of 3', 'Set of 6']),
                    $f('Stainless Steel Spice Rack', 'Spice Rack', 'home', 'Spice Racks', 32.99, 0.6, ['spice rack', 'spice organizer', 'wall spice rack'], ['2-Tier', '3-Tier']),
                    $f('Under Sink Organizer', 'Under Sink', 'home', 'Cabinet Organizers', 29.99, 0.7, ['under sink organizer', 'cabinet organizer', 'bathroom storage'], ['Single', 'Double']),
                    $f('Velvet Clothes Hangers 50-Pack', 'Hangers', 'home', 'Hangers', 27.99, 0.9, ['velvet hangers', 'non slip hangers', 'slim hangers'], []),
                ],
            ],
            [
                'slug' => 'kestrel', 'name' => 'Kestrel Outdoors', 'brand' => 'Kestrel', 'timezone' => 'Europe/London',
                'marketplaces' => ['US', 'UK'], 'scale' => 0.45,
                'families' => [
                    $f('Ultralight Camping Hammock', 'Hammock', 'outdoor', 'Hammocks', 34.99, 1, ['camping hammock', 'portable hammock', 'hammock with straps'], ['Single', 'Double']),
                    $f('Insulated Water Bottle', 'Water Bottle', 'outdoor', 'Water Bottles', 24.99, 0.9, ['insulated water bottle', 'stainless water bottle', 'sports bottle'], ['20 oz', '32 oz', '40 oz']),
                    $f('LED Camping Lantern', 'Lantern', 'outdoor', 'Camping Lanterns', 19.99, 0.6, ['camping lantern', 'led lantern', 'rechargeable lantern'], ['2-Pack', '4-Pack']),
                    $f('Trekking Poles Carbon', 'Trekking Poles', 'outdoor', 'Trekking Poles', 49.99, 0.45, ['trekking poles', 'hiking poles', 'walking sticks'], []),
                    $f('Waterproof Dry Bag', 'Dry Bag', 'outdoor', 'Dry Bags', 17.99, 0.7, ['dry bag', 'waterproof bag', 'kayak dry bag'], ['10L', '20L', '30L']),
                ],
            ],
        ];
    }
}
