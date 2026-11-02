<?php

/*
| Data Feeder: import types (canonical targets), source adapters, Amazon markets and fee
| categories. Column aliases come from the audited WavesRX workbook (reports/biweekly-audit-
| 2026-10-27, "Scale Insights (US|CA|AU|UK|FR)" header row and "Sellerboard (EU)" metrics); anything
| not listed here is mapped by the user in the preview step. See docs/data-feeder.md.
*/

$money = ['type' => 'money'];
$int = ['type' => 'integer'];

return [
    'limits' => [
        'max_file_bytes' => (int) env('IMPORT_MAX_FILE_BYTES', 20 * 1024 * 1024),
        'max_rows' => (int) env('IMPORT_MAX_ROWS', 100_000),
        // Total uncompressed size of an XLSX (zip-bomb guard)
        'max_xlsx_expanded_bytes' => (int) env('IMPORT_MAX_XLSX_EXPANDED_BYTES', 100 * 1024 * 1024),
        'max_xlsx_entries' => 2_000,
        'max_columns' => 200,
        'header_scan_rows' => 25,
        'sample_rows' => 10,
        // Original files are kept privately this many days (null = keep)
        'retain_files_days' => env('IMPORT_RETAIN_FILES_DAYS', 365),
    ],

    'types' => [
        // Marketplace-level daily totals (Scale Insights "daily metrics" tabs)
        'marketplace_daily_metrics' => [
            'label' => 'Marketplace daily metrics',
            'table' => 'marketplace_daily_metrics',
            'period' => 'row_date',
            'requires' => ['market'],
            'fields' => [
                'start_date' => ['type' => 'date', 'required' => true, 'label' => 'Date', 'aliases' => ['Start Date', 'Date', 'Day']],
                'end_date' => ['type' => 'date', 'required' => false, 'label' => 'End date (must equal date)', 'aliases' => ['End Date']],
                'sales' => $money + ['required' => true, 'label' => 'Sales', 'aliases' => ['Sales', 'Ordered Product Sales', 'Revenue']],
                'units' => $int + ['required' => true, 'label' => 'Units', 'aliases' => ['Units', 'Units Ordered']],
                'ppc_cost' => $money + ['required' => true, 'label' => 'PPC cost', 'aliases' => ['PPC Cost', 'Ad Spend', 'Advertising Cost']],
                'ppc_sales' => $money + ['required' => true, 'label' => 'PPC sales', 'aliases' => ['PPC Sales', 'Ad Sales']],
                'ppc_orders' => $int + ['required' => true, 'label' => 'PPC orders', 'aliases' => ['PPC Orders', 'Ad Orders']],
                'ppc_units' => $int + ['required' => true, 'label' => 'PPC units', 'aliases' => ['PPC Units', 'Ad Units']],
                'ppc_impressions' => $int + ['required' => true, 'label' => 'PPC impressions', 'aliases' => ['PPC Impressions', 'Impressions']],
                'ppc_clicks' => $int + ['required' => true, 'label' => 'PPC clicks', 'aliases' => ['PPC Clicks', 'Clicks']],
                'orders' => $int + ['required' => false, 'label' => 'Orders', 'aliases' => ['Orders']],
                'sessions' => $int + ['required' => false, 'label' => 'Sessions', 'aliases' => ['Sessions']],
                'refund_units' => $int + ['required' => false, 'label' => 'Refund units', 'aliases' => ['Refund Units']],
                'refund_cost' => $money + ['required' => false, 'label' => 'Refund cost', 'aliases' => ['Refund Cost']],
                'promotion_value' => $money + ['required' => false, 'label' => 'Promotion value', 'aliases' => ['Promotion Value']],
                'referral_fees' => $money + ['required' => false, 'label' => 'Referral fees', 'aliases' => ['Referral Fees']],
                'fulfillment_fees' => $money + ['required' => false, 'label' => 'Fulfillment fees', 'aliases' => ['Fulfillment Fees', 'FBA Fees']],
                'cost_of_goods' => $money + ['required' => false, 'label' => 'Cost of goods', 'aliases' => ['Cost of Goods', 'COGS']],
                'vat' => $money + ['required' => false, 'label' => 'VAT', 'aliases' => ['VAT']],
                'recoverable_vat_on_fees' => $money + ['required' => false, 'label' => 'Recoverable VAT on fees', 'aliases' => ['Recoverable VAT on Fees']],
                'promotions' => $int + ['required' => false, 'label' => 'Promotions (count)', 'aliases' => ['Promotions']],
                // Reference values: Scale Insights derives them (Payout = sales − fees − refunds − PPC − promotions;
                // Profits = Payout − COGS). Kept as exported for reconciliation, never used as inputs.
                'payout' => $money + ['required' => false, 'label' => 'Payout (as exported)', 'aliases' => ['Payout']],
                'profits' => $money + ['required' => false, 'label' => 'Profit (as exported)', 'aliases' => ['Profits', 'Profit']],
            ],
            // Ratios and splits the source calculates; the dashboard recomputes them from the imported totals
            'ignored' => [
                'ROI', 'Margin', 'Refund/Unit', 'Organic Orders', 'Organic Units', 'Conversions', 'Unit Session %',
                'PPC Sales %', 'Cost Per Click', 'PPC Conversions', 'ACOS', 'TACOS', 'CTR', 'PPC Cost Per Order',
                'Avg Sales Price', 'PPC Data',
            ],
        ],

        // Marketplace totals for an explicit period (Sellerboard country totals)
        'marketplace_period_metrics' => [
            'label' => 'Marketplace period totals',
            'table' => 'marketplace_period_metrics',
            'period' => 'batch_or_row',
            'requires' => [],
            'fields' => [
                'market' => ['type' => 'market', 'required' => false, 'label' => 'Marketplace / country', 'aliases' => ['Marketplace', 'Market', 'Country']],
                'currency' => ['type' => 'currency', 'required' => false, 'label' => 'Currency', 'aliases' => ['Currency']],
                'period_start' => ['type' => 'date', 'required' => false, 'label' => 'Period start', 'aliases' => ['Period Start', 'Start Date', 'From']],
                'period_end' => ['type' => 'date', 'required' => false, 'label' => 'Period end', 'aliases' => ['Period End', 'End Date', 'To']],
                'sales' => $money + ['required' => true, 'label' => 'Sales', 'aliases' => ['Sales', 'Revenue']],
                'units' => $int + ['required' => true, 'label' => 'Units', 'aliases' => ['Units']],
                'advertising_cost' => $money + ['required' => true, 'label' => 'Advertising cost', 'aliases' => ['Advertising Cost', 'Advertising', 'Ads', 'PPC Cost']],
                'net_profit' => $money + ['required' => true, 'label' => 'Net profit (as exported)', 'aliases' => ['Net Profit', 'Net profit']],
                'orders' => $int + ['required' => false, 'label' => 'Orders', 'aliases' => ['Orders']],
                'refunds' => $money + ['required' => false, 'label' => 'Refunds', 'aliases' => ['Refunds', 'Refund Cost']],
                'amazon_fees' => $money + ['required' => false, 'label' => 'Amazon fees', 'aliases' => ['Amazon Fees', 'Fees']],
                'cost_of_goods' => $money + ['required' => false, 'label' => 'Cost of goods', 'aliases' => ['Cost of Goods', 'COGS']],
            ],
            'ignored' => ['Total', 'TACOS', 'Margin', 'ROI'],
        ],

        // Effective-dated product unit costs
        'product_costs' => [
            'label' => 'Product COGS',
            'table' => 'product_costs',
            'period' => 'effective_date',
            'requires' => [],
            'fields' => [
                'asin' => ['type' => 'asin', 'required' => false, 'label' => 'ASIN', 'aliases' => ['ASIN']],
                'sku' => ['type' => 'text', 'required' => false, 'label' => 'SKU', 'aliases' => ['SKU', 'Seller SKU', 'MSKU']],
                'marketplace' => ['type' => 'dashboard_marketplace', 'required' => false, 'label' => 'Marketplace (blank = all)', 'aliases' => ['Marketplace', 'Market']],
                'unit_cost' => $money + ['required' => true, 'label' => 'Unit cost', 'aliases' => ['Unit Cost', 'COGS', 'Cost of Goods', 'Cost']],
                'currency' => ['type' => 'currency', 'required' => false, 'label' => 'Currency', 'aliases' => ['Currency']],
                'effective_from' => ['type' => 'date', 'required' => true, 'label' => 'Effective from', 'aliases' => ['Effective From', 'Effective Date', 'From']],
                'supplier_cost' => $money + ['required' => false, 'label' => 'Supplier cost', 'aliases' => ['Supplier Cost']],
                'notes' => ['type' => 'text', 'required' => false, 'label' => 'Notes', 'aliases' => ['Notes', 'Note']],
                'reference' => ['type' => 'text', 'required' => false, 'label' => 'Reference', 'aliases' => ['Reference', 'PO', 'Invoice']],
            ],
            'ignored' => [],
        ],

        // The product catalog (until the SP-API catalog integration exists): one row per ASIN, or
        // per ASIN and marketplace when prices differ. Imports only add (docs/data-feeder.md).
        'products' => [
            'label' => 'Product catalog',
            'table' => 'products',
            'period' => 'none',
            'requires' => [],
            'fields' => [
                'asin' => ['type' => 'asin', 'required' => true, 'label' => 'ASIN', 'aliases' => ['ASIN', 'Child ASIN', '(Child) ASIN']],
                'title' => ['type' => 'text', 'required' => true, 'label' => 'Title', 'aliases' => ['Title', 'Product Title', 'Product Name', 'Item Name', 'Name', 'Product']],
                'sku' => ['type' => 'text', 'required' => false, 'label' => 'SKU', 'aliases' => ['SKU', 'Seller SKU', 'MSKU']],
                'parent_asin' => ['type' => 'asin', 'required' => false, 'label' => 'Parent ASIN', 'aliases' => ['Parent ASIN', '(Parent) ASIN']],
                'parent_title' => ['type' => 'text', 'required' => false, 'label' => 'Parent title', 'aliases' => ['Parent Title', 'Parent Name']],
                'brand' => ['type' => 'text', 'required' => false, 'label' => 'Brand', 'aliases' => ['Brand']],
                'category' => ['type' => 'text', 'required' => false, 'label' => 'Category', 'aliases' => ['Category', 'Product Category']],
                'marketplace' => ['type' => 'dashboard_marketplace', 'required' => false, 'label' => "Marketplace (blank = all of the client's)", 'aliases' => ['Marketplace', 'Market', 'Country']],
                'price' => $money + ['required' => false, 'label' => 'Price (local currency)', 'aliases' => ['Price', 'Your Price', 'Sale Price', 'Listing Price']],
                'launch_date' => ['type' => 'date', 'required' => false, 'label' => 'Launch date', 'aliases' => ['Launch Date', 'Open Date', 'Release Date']],
                'image_url' => ['type' => 'url', 'required' => false, 'label' => 'Image URL', 'aliases' => ['Image URL', 'Image', 'Main Image', 'Image Link']],
            ],
            'ignored' => [],
        ],
    ],

    // When several sources imported the same marketplace day, reports use the first one listed
    // (sources are never added together)
    'daily_source_priority' => ['scale_insights', 'generic'],

    'sources' => [
        'scale_insights' => [
            'label' => 'Scale Insights',
            'types' => ['marketplace_daily_metrics'],
            // The export has a title block; the header row contains these columns
            'header_markers' => ['Start Date', 'Sales'],
            'note' => 'Daily metrics tab, one marketplace per file or sheet. Header row is detected automatically (row 3 in the audited exports); a repeated header row is skipped.',
        ],
        'sellerboard' => [
            'label' => 'Sellerboard',
            'types' => ['marketplace_period_metrics', 'product_costs', 'products'],
            'header_markers' => ['Sales', 'Units'],
            'note' => 'Flat table: one row per marketplace (and optionally per period). The Sellerboard dashboard block layout must be flattened first; no native Sellerboard export sample has been provided.',
        ],
        'generic' => [
            'label' => 'Other / generic CSV or XLSX',
            'types' => ['marketplace_daily_metrics', 'marketplace_period_metrics', 'product_costs', 'products'],
            'header_markers' => [],
            'note' => 'Any flat table. Map each column in the preview step.',
        ],
    ],

    // Amazon marketplaces accepted on imported facts and fees (wider than the dashboard's four)
    'markets' => [
        'US' => 'USD', 'CA' => 'CAD', 'MX' => 'MXN', 'BR' => 'BRL',
        'UK' => 'GBP', 'DE' => 'EUR', 'FR' => 'EUR', 'ES' => 'EUR', 'IT' => 'EUR', 'NL' => 'EUR',
        'BE' => 'EUR', 'IE' => 'EUR', 'SE' => 'SEK', 'PL' => 'PLN', 'TR' => 'TRY',
        'AE' => 'AED', 'SA' => 'SAR', 'EG' => 'EGP', 'IN' => 'INR', 'JP' => 'JPY', 'SG' => 'SGD', 'AU' => 'AUD',
    ],

    // Country names in exports (Sellerboard "Germany (EUR)") → market codes
    'market_aliases' => [
        'united states' => 'US', 'usa' => 'US', 'canada' => 'CA', 'mexico' => 'MX', 'brazil' => 'BR',
        'united kingdom' => 'UK', 'gb' => 'UK', 'great britain' => 'UK', 'germany' => 'DE', 'france' => 'FR',
        'spain' => 'ES', 'italy' => 'IT', 'netherlands' => 'NL', 'belgium' => 'BE', 'ireland' => 'IE',
        'sweden' => 'SE', 'poland' => 'PL', 'turkey' => 'TR', 'united arab emirates' => 'AE', 'saudi arabia' => 'SA',
        'egypt' => 'EG', 'india' => 'IN', 'japan' => 'JP', 'singapore' => 'SG', 'australia' => 'AU',
    ],

    /*
    | Fee categories for manual entry. `markets` limits where a category applies (null = all).
    | `fact_column` marks categories that are already part of the per-ASIN fact table: manual
    | entries for those are kept for reconciliation and are never added to Profit (no double
    | counting). Amounts: positive = charged to the seller, negative = credit/reimbursement.
    */
    'fee_categories' => [
        'referral_fee' => ['label' => 'Referral fee', 'fact_column' => 'referral_fees', 'markets' => null],
        'fba_fulfillment_fee' => ['label' => 'FBA per-unit fulfilment fee', 'fact_column' => 'fba_fees', 'markets' => null],
        'fba_storage_fee' => ['label' => 'FBA storage fee', 'fact_column' => 'storage_fees', 'markets' => null],
        'fba_long_term_storage_fee' => ['label' => 'FBA long-term / aged inventory storage fee', 'fact_column' => null, 'markets' => null],
        'inbound_placement_fee' => ['label' => 'FBA inbound placement fee', 'fact_column' => null, 'markets' => ['US']],
        'inbound_transportation' => ['label' => 'Inbound transportation', 'fact_column' => null, 'markets' => null],
        'inbound_convenience_fee' => ['label' => 'FBA inbound convenience fee', 'fact_column' => null, 'markets' => null],
        'awd_storage_fee' => ['label' => 'AWD storage fee', 'fact_column' => null, 'markets' => ['US']],
        'awd_processing_fee' => ['label' => 'AWD processing fee', 'fact_column' => null, 'markets' => ['US']],
        'awd_transportation_fee' => ['label' => 'AWD transportation fee', 'fact_column' => null, 'markets' => ['US']],
        'fba_removal_fee' => ['label' => 'FBA removal / disposal fee', 'fact_column' => null, 'markets' => null],
        'refund_administration_fee' => ['label' => 'Refund administration fee', 'fact_column' => null, 'markets' => null],
        'deal_fee' => ['label' => 'Deal / coupon performance or participation fee', 'fact_column' => null, 'markets' => null],
        'subscription_fee' => ['label' => 'Seller subscription fee', 'fact_column' => null, 'markets' => null],
        'reimbursement' => ['label' => 'Reimbursement / compensated clawback (credit)', 'fact_column' => null, 'markets' => null],
        'misc_adjustment' => ['label' => 'Miscellaneous adjustment', 'fact_column' => null, 'markets' => null],
        'other' => ['label' => 'Other Amazon charge', 'fact_column' => null, 'markets' => null],
    ],
];
