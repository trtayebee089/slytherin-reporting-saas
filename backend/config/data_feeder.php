<?php

/*
| Data Feeder: import types (canonical targets), source adapters, Amazon markets and fee
| categories. Column aliases come from the audited WavesRX workbook (reports/biweekly-audit-
| 2026-10-27, "Scale Insights (US|CA|AU|UK|FR)" header row and "Sellerboard (EU)" metrics); anything
| not listed here is mapped by the user in the preview step. See docs/data-feeder.md.
*/

$money = ['type' => 'money'];
$int = ['type' => 'integer'];

// Ratios Scale Insights calculates. Imported and kept exactly as exported (percentages as
// fractions, 5.56 % = 0.0556) in the row's exported_ratios, for reference and reconciliation:
// the dashboard always recomputes its own ratios from the raw totals.
$ratio = fn (string $label, array $aliases) => ['type' => 'ratio', 'required' => false, 'store' => 'exported_ratios', 'label' => "$label (as exported)", 'aliases' => $aliases];
$scaleInsightsRatios = [
    'refund_per_unit' => $ratio('Refund / unit', ['Refund/Unit', 'Refund per Unit']),
    'conversions' => $ratio('Conversions', ['Conversions']),
    'unit_session_pct' => $ratio('Unit session %', ['Unit Session %', 'Unit Session Percentage']),
    'tacos' => $ratio('TACoS', ['TACOS', 'TACoS']),
    'roi' => $ratio('ROI', ['ROI']),
    'margin' => $ratio('Margin', ['Margin']),
    'acos' => $ratio('ACoS', ['ACOS', 'ACoS']),
    'ppc_sales_pct' => $ratio('PPC sales %', ['PPC Sales %']),
    'ppc_ctr' => $ratio('PPC CTR', ['PPC CTR', 'CTR']),
    'ppc_conversion' => $ratio('PPC conversion', ['PPC Conversion', 'PPC Conversions']),
    'cost_per_click' => $ratio('Cost per click', ['Cost Per Click', 'CPC']),
    'ppc_cost_per_order' => $ratio('PPC cost per order', ['PPC Cost Per Order']),
    'avg_sales_price' => $ratio('Average sales price', ['Avg Sales Price', 'Average Sales Price']),
];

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
                'organic_orders' => $int + ['required' => false, 'label' => 'Organic orders', 'aliases' => ['Organic Orders']],
                'organic_units' => $int + ['required' => false, 'label' => 'Organic units', 'aliases' => ['Organic Units']],
            ] + $scaleInsightsRatios,
            // A section label some exports repeat as a column; it holds no data
            'ignored' => ['PPC Data'],
        ],

        // Per-ASIN daily figures (Scale Insights "Product Sales Trend": one row per product and day).
        // Feeds the per-product reports; marketplace totals keep coming from the daily metrics above.
        'product_daily_metrics' => [
            'label' => 'Product daily metrics (per ASIN)',
            'table' => 'daily_product_metrics',
            'period' => 'row_date',
            'requires' => ['market'],
            'fields' => [
                'start_date' => ['type' => 'date', 'required' => true, 'label' => 'Date', 'aliases' => ['Start Date', 'Date', 'Day']],
                'end_date' => ['type' => 'date', 'required' => false, 'label' => 'End date (must equal date)', 'aliases' => ['End Date']],
                // "NA" marks a line that belongs to no product (e.g. Sponsored Brands spend): kept as unattributed ad metrics
                'asin' => ['type' => 'asin_or_none', 'required' => true, 'label' => 'ASIN', 'aliases' => ['ASIN', 'Child ASIN']],
                'parent_asin' => ['type' => 'asin_or_none', 'required' => false, 'label' => 'Parent ASIN', 'aliases' => ['Parent', 'Parent ASIN']],
                'sku' => ['type' => 'text', 'required' => false, 'label' => 'SKU', 'aliases' => ['SKU', 'Seller SKU']],
                'title' => ['type' => 'text', 'required' => false, 'label' => 'Product name', 'aliases' => ['Short Name', 'Title', 'Product Name', 'Name']],
                'sales' => $money + ['required' => true, 'label' => 'Sales', 'aliases' => ['Sales', 'Ordered Product Sales', 'Revenue']],
                'units' => $int + ['required' => true, 'label' => 'Units', 'aliases' => ['Units', 'Units Ordered']],
                'orders' => $int + ['required' => false, 'label' => 'Orders', 'aliases' => ['Orders']],
                'organic_orders' => $int + ['required' => false, 'label' => 'Organic orders', 'aliases' => ['Organic Orders']],
                'organic_units' => $int + ['required' => false, 'label' => 'Organic units', 'aliases' => ['Organic Units']],
                'sessions' => $int + ['required' => false, 'label' => 'Sessions', 'aliases' => ['Sessions']],
                'refund_units' => $int + ['required' => false, 'label' => 'Refund units', 'aliases' => ['Refund Units']],
                'refund_cost' => $money + ['required' => false, 'label' => 'Refund cost', 'aliases' => ['Refund Cost', 'Refunds']],
                'promotion_value' => $money + ['required' => false, 'label' => 'Promotion value', 'aliases' => ['Promotion Value']],
                'promotions' => $int + ['required' => false, 'label' => 'Promotions (count)', 'aliases' => ['Promotions']],
                'vat' => $money + ['required' => false, 'label' => 'VAT', 'aliases' => ['VAT']],
                'recoverable_vat_on_fees' => $money + ['required' => false, 'label' => 'Recoverable VAT on fees', 'aliases' => ['Recoverable VAT on Fees']],
                'referral_fees' => $money + ['required' => false, 'label' => 'Referral fees', 'aliases' => ['Referral Fees']],
                'fulfillment_fees' => $money + ['required' => false, 'label' => 'Fulfillment fees', 'aliases' => ['Fulfillment Fees', 'FBA Fees']],
                'cost_of_goods' => $money + ['required' => false, 'label' => 'Cost of goods', 'aliases' => ['Cost of Goods', 'COGS']],
                'ppc_cost' => $money + ['required' => false, 'label' => 'PPC cost', 'aliases' => ['PPC Cost', 'Ad Spend', 'Advertising Cost']],
                'ppc_sales' => $money + ['required' => false, 'label' => 'PPC sales', 'aliases' => ['PPC Sales', 'Ad Sales']],
                'ppc_orders' => $int + ['required' => false, 'label' => 'PPC orders', 'aliases' => ['PPC Orders', 'Ad Orders']],
                'ppc_units' => $int + ['required' => false, 'label' => 'PPC units', 'aliases' => ['PPC Units', 'Ad Units']],
                'ppc_impressions' => $int + ['required' => false, 'label' => 'PPC impressions', 'aliases' => ['PPC Impressions', 'Impressions']],
                'ppc_clicks' => $int + ['required' => false, 'label' => 'PPC clicks', 'aliases' => ['PPC Clicks', 'Clicks']],
                'payout' => $money + ['required' => false, 'label' => 'Payout (as exported)', 'aliases' => ['Payout']],
                'profits' => $money + ['required' => false, 'label' => 'Profit (as exported)', 'aliases' => ['Profits', 'Profit']],
            ] + $scaleInsightsRatios,
            'ignored' => ['PPC Data'],
        ],

        /*
        | Sellerboard "Orders" report: one row per order line (order number, date, ASIN, units,
        | sales, promo, refunds, Amazon fees, COGS, net profit). Lines are added up per ASIN and day
        | and merged into daily_product_metrics: only the columns this report knows are written, so
        | ad and session figures from Scale Insights stay as they are (12 Nov 2026).
        */
        'product_order_lines' => [
            'label' => 'Product orders (per order line)',
            'table' => 'daily_product_metrics',
            'period' => 'row_date',
            'requires' => ['market'],
            'fields' => [
                'order_number' => ['type' => 'text', 'required' => true, 'label' => 'Order number', 'aliases' => ['Order number', 'Order Number', 'Amazon Order Id', 'Order ID']],
                'order_date' => ['type' => 'date', 'required' => true, 'label' => 'Order date', 'aliases' => ['Order date', 'Order Date', 'Purchase Date']],
                'asin' => ['type' => 'asin', 'required' => true, 'label' => 'ASIN', 'aliases' => ['ASIN']],
                'sku' => ['type' => 'text', 'required' => false, 'label' => 'SKU', 'aliases' => ['SKU']],
                'title' => ['type' => 'text', 'required' => false, 'label' => 'Product name', 'aliases' => ['Product', 'Product Name', 'Title']],
                'units' => $int + ['required' => false, 'label' => 'Units', 'aliases' => ['Units', 'Quantity']],
                'refund_units' => $int + ['required' => false, 'label' => 'Refunded units', 'aliases' => ['Refunds']],
                'sales' => $money + ['required' => false, 'label' => 'Sales', 'aliases' => ['Sales']],
                'promotion_value' => $money + ['required' => false, 'label' => 'Promo', 'aliases' => ['Promo', 'Promotion']],
                // Sellerboard spells it with a Cyrillic "с" ("Refund сost")
                'refund_cost' => $money + ['required' => false, 'label' => 'Refund cost', 'aliases' => ['Refund cost', 'Refund сost', 'Refund Cost']],
                'amazon_fees' => $money + ['required' => false, 'label' => 'Amazon fees (referral + FBA)', 'aliases' => ['Amazon fees', 'Amazon Fees']],
                'cost_of_goods' => $money + ['required' => false, 'label' => 'Cost of goods', 'aliases' => ['Cost of Goods', 'COGS']],
                'profits' => $money + ['required' => false, 'label' => 'Net profit (as exported)', 'aliases' => ['Net profit', 'Net Profit']],
            ],
            'ignored' => ['Sellable Quota', 'Shipping', 'Gross profit', 'Expenses', 'Margin', 'ROI', 'Coupon', 'Comment'],
        ],

        /*
        | Sellerboard "Products" report (Dashboard › Products, exported): one row per product (SKU)
        | for a date range, no order numbers. The team's file stacks many ranges in one CSV, each block
        | starting with a repeated header row that carries its range ("Aug 2026*" = the whole month).
        | SKU rows of one ASIN are summed; each ASIN's range is spread evenly over its days into
        | daily_product_metrics. Where ranges overlap, a day is taken from the range matching a
        | target period (1–10, 11–20, 21–end), else the shortest, else the later block (26 Nov 2026).
        */
        'product_period_report' => [
            'label' => 'Product report (per product, for a date range)',
            'table' => 'daily_product_metrics',
            'period' => 'row_date',
            'requires' => ['market'],
            'fields' => [
                // Text: a block may give a month ("Aug 2026*") instead of a date. Without date columns
                // (Dashboard "Products, group by parent") the batch period is used: entered on upload,
                // or read from the Sellerboard file name (…_DD_MM_YYYY-DD_MM_YYYY_…)
                'start_date' => ['type' => 'text', 'required' => false, 'label' => 'Start date', 'aliases' => ['Start Date', 'From']],
                'end_date' => ['type' => 'text', 'required' => false, 'label' => 'End date', 'aliases' => ['End Date', 'To']],
                'asin' => ['type' => 'asin', 'required' => true, 'label' => 'ASIN', 'aliases' => ['ASIN']],
                'sku' => ['type' => 'text', 'required' => false, 'label' => 'SKU', 'aliases' => ['SKU']],
                'title' => ['type' => 'text', 'required' => false, 'label' => 'Product name', 'aliases' => ['Product', 'Product Name', 'Title']],
                'units' => $int + ['required' => false, 'label' => 'Units', 'aliases' => ['Units']],
                'refund_units' => $int + ['required' => false, 'label' => 'Refunded units', 'aliases' => ['Refunds']],
                'sales' => $money + ['required' => false, 'label' => 'Sales', 'aliases' => ['Sales']],
                'promotion_value' => $money + ['required' => false, 'label' => 'Promo', 'aliases' => ['Promo', 'Promotion']],
                'ad_spend' => $money + ['required' => false, 'label' => 'Ad spend (all ads)', 'aliases' => ['Ads', 'Advertising', 'Advertising cost']],
                'refund_cost' => $money + ['required' => false, 'label' => 'Refund cost', 'aliases' => ['Refund cost', 'Refund сost', 'Refund Cost']],
                'amazon_fees' => $money + ['required' => false, 'label' => 'Amazon fees (referral + FBA)', 'aliases' => ['Amazon fees', 'Amazon Fees']],
                'cost_of_goods' => $money + ['required' => false, 'label' => 'Cost of goods', 'aliases' => ['Cost of Goods', 'COGS']],
                'profits' => $money + ['required' => false, 'label' => 'Net profit (as exported)', 'aliases' => ['Net profit', 'Net Profit']],
                'payout' => $money + ['required' => false, 'label' => 'Estimated payout', 'aliases' => ['Estimated payout', 'Payout']],
                'sessions' => $int + ['required' => false, 'label' => 'Sessions', 'aliases' => ['Sessions']],
            ],
            'ignored' => [
                'Sponsored products (PPC)', 'Sponsored Display', 'Sponsored brands (HSA)', 'Sponsored Brands Video', 'Full-Funnel ads',
                'Google ads', 'Facebook ads', '% Refunds', 'Sellable Quota', 'Shipping', 'Gross profit', 'Expenses', 'Margin', 'ROI',
                'BSR', 'Real ACOS', 'Unit Session Percentage', 'Average Sales Price',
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

        // Shopify store daily report (Analytics › Reports, by day). Aliases are the export's own
        // headers; the ratios it adds (conversion rate, AOV, gross margin) are recomputed.
        'shopify_daily_metrics' => [
            'label' => 'Shopify daily sales report',
            'table' => 'shopify_daily_metrics',
            'period' => 'row_date',
            'requires' => [],
            'fields' => [
                'date' => ['type' => 'date', 'required' => true, 'label' => 'Day', 'aliases' => ['Day', 'Date']],
                'total_sales' => $money + ['required' => true, 'label' => 'Total sales', 'aliases' => ['Total sales', 'Total Sales']],
                'sessions' => $int + ['required' => true, 'label' => 'Sessions', 'aliases' => ['Sessions', 'Online store sessions']],
                'orders' => $int + ['required' => true, 'label' => 'Orders', 'aliases' => ['Orders']],
                'checkout_sessions' => $int + ['required' => false, 'label' => 'Sessions that completed checkout', 'aliases' => ['Sessions that completed checkout', 'Sessions converted']],
                'gross_sales' => $money + ['required' => false, 'label' => 'Gross sales', 'aliases' => ['Gross sales']],
                'discounts' => $money + ['required' => false, 'label' => 'Discounts', 'aliases' => ['Discounts']],
                'cart_sessions' => $int + ['required' => false, 'label' => 'Sessions with cart additions', 'aliases' => ['Sessions with cart additions', 'Added to cart']],
                'returning_customers' => $int + ['required' => false, 'label' => 'Returning customers', 'aliases' => ['Returning customers']],
                'gross_profit' => $money + ['required' => false, 'label' => 'Gross profit (as exported)', 'aliases' => ['Gross profit']],
            ],
            'ignored' => ['Conversion rate', 'Average order value', 'Gross margin'],
        ],

        // Store costs and ad results gathered for the Shopify report: Meta Ads results and the
        // Sellerboard-tracked costs. One row per period (a day is a period too). Every amount is
        // optional, so each source fills only its own columns.
        'shopify_period_costs' => [
            'label' => 'Shopify ads & costs (Meta, Sellerboard)',
            'table' => 'shopify_period_costs',
            'period' => 'batch_or_row',
            'requires' => [],
            'fields' => [
                'date' => ['type' => 'date', 'required' => false, 'label' => 'Day (one-day period)', 'aliases' => ['Day', 'Date']],
                'period_start' => ['type' => 'date', 'required' => false, 'label' => 'Period start', 'aliases' => ['Period Start', 'Start Date', 'From', 'Reporting starts']],
                'period_end' => ['type' => 'date', 'required' => false, 'label' => 'Period end', 'aliases' => ['Period End', 'End Date', 'To', 'Reporting ends']],
                'currency' => ['type' => 'currency', 'required' => false, 'label' => 'Currency', 'aliases' => ['Currency']],
                'shopify_sales' => $money + ['required' => false, 'label' => 'Shopify Sales (period financials)', 'aliases' => ['Shopify Sales', 'Shopify sales']],
                'meta_ad_sales' => $money + ['required' => false, 'label' => 'Meta ad sales', 'aliases' => ['Purchases conversion value', 'Website purchases conversion value', 'Meta Ad Sales', 'Ad Sales (Meta)']],
                'meta_ad_orders' => $int + ['required' => false, 'label' => 'Meta ad orders', 'aliases' => ['Purchases', 'Website purchases', 'Meta Ad Orders', 'Ad Orders (Meta)']],
                'meta_ad_spend' => $money + ['required' => false, 'label' => 'Meta ad spend', 'aliases' => ['Amount spent (USD)', 'Amount spent', 'Meta Ad Spend', 'Ad Spend (Meta)', 'Advertising cost (Facebook)']],
                'meta_clicks' => $int + ['required' => false, 'label' => 'Meta clicks (all)', 'aliases' => ['Clicks (all)', 'Clicks']],
                'meta_impressions' => $int + ['required' => false, 'label' => 'Meta impressions', 'aliases' => ['Impressions']],
                'meta_adds_to_cart' => $int + ['required' => false, 'label' => 'Meta adds to cart', 'aliases' => ['Adds to cart', 'Website adds to cart', 'Meta Adds to Cart']],
                'meta_content_views' => $int + ['required' => false, 'label' => 'Meta content views', 'aliases' => ['Content views', 'Website content views', 'Meta Content Views']],
                // Not stored: when an export has no Clicks / Impressions columns, they are worked out
                // from spend ÷ CPC (all) and clicks ÷ CTR (all). Meta exports CTR as a percent number.
                'meta_cpc' => $money + ['required' => false, 'label' => 'Meta CPC (all), to work out clicks', 'aliases' => ['CPC (all)', 'CPC (all) (USD)', 'CPC (cost per link click)']],
                'meta_ctr' => $money + ['required' => false, 'label' => 'Meta CTR (all) %, to work out impressions', 'aliases' => ['CTR (all)']],
                // Ad set / campaign breakdown: rows of the same period are added together
                'ad_set_name' => ['type' => 'text', 'required' => false, 'label' => 'Ad set / campaign (rows of a period are added up)', 'aliases' => ['Ad set name', 'Campaign name', 'Ad name']],
                'google_ad_spend' => $money + ['required' => false, 'label' => 'Google Ads spend', 'aliases' => ['Google Ads', 'Google Ad Spend', 'Ad Spend (Google)', 'Advertising cost (Google)']],
                'shipping_costs' => $money + ['required' => false, 'label' => 'Shipping costs', 'aliases' => ['Shipping', 'Shipping costs', 'Shipping Cost']],
                'payment_fees' => $money + ['required' => false, 'label' => 'Payment fees', 'aliases' => ['Payment fees', 'Payment Fees', 'Transaction fees']],
                'cost_of_goods' => $money + ['required' => false, 'label' => 'Cost of goods', 'aliases' => ['Cost of Goods', 'COGS', 'Cost of Good']],
                'taxes' => $money + ['required' => false, 'label' => 'Taxes', 'aliases' => ['Taxes', 'Tax', 'Sales tax']],
                'mcf_fees' => $money + ['required' => false, 'label' => 'Amazon MCF fulfilment fees', 'aliases' => ['MCF', 'MCF Fees', 'Amazon MCF', 'Multi-Channel Fulfillment', 'Amazon fees -> FBA fee (MCF)', 'FBA fee (MCF)']],
            ],
            'ignored' => ['Month', 'Week', 'ROAS', 'Purchase ROAS (return on ad spend)', 'Margin', 'CONTRIBUTION PROFIT', 'Contribution profit', 'Note', 'Notes', '% of Revenue'],
            // A row that has its dates but no amounts is an unfilled template row: skipped, not rejected
            'skip_rows_without' => ['shopify_sales', 'meta_ad_sales', 'meta_ad_orders', 'meta_ad_spend', 'meta_clicks', 'meta_impressions', 'meta_adds_to_cart', 'meta_content_views', 'google_ad_spend', 'shipping_costs', 'payment_fees', 'cost_of_goods', 'taxes', 'mcf_fees'],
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
                // Optional: a row without a date is the product's cost for all dates (stored from 2000-01-01)
                'effective_from' => ['type' => 'date', 'required' => false, 'label' => 'Effective from (blank = all dates)', 'aliases' => ['Effective From', 'Effective Date', 'From']],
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

    // Shopify ads & costs: when two sources give the same field for the same period, the first wins
    'shopify_cost_source_priority' => ['manual', 'template', 'sellerboard', 'meta_ads', 'meta_api', 'generic'],

    'sources' => [
        'scale_insights' => [
            'label' => 'Scale Insights',
            'types' => ['marketplace_daily_metrics', 'product_daily_metrics'],
            // The export has a title block; the header row contains these columns
            'header_markers' => ['Start Date', 'Sales'],
            'note' => 'One marketplace per file or sheet. "Sales Trend" (one row per day) is Marketplace daily metrics; "Product Sales Trend" (one row per ASIN and day, with Parent, ASIN, SKU and Short Name) is Product daily metrics. Every column is imported; the header row is detected automatically.',
        ],
        'sellerboard' => [
            'label' => 'Sellerboard',
            'types' => ['marketplace_period_metrics', 'product_costs', 'products', 'shopify_period_costs'],
            'header_markers' => ['Sales', 'Units'],
            'note' => 'Flat table: one row per marketplace (and optionally per period). The Sellerboard dashboard block layout must be flattened first; no native Sellerboard export sample has been provided.',
        ],
        'sellerboard_orders' => [
            'label' => 'Sellerboard Orders report',
            'types' => ['product_order_lines'],
            'header_markers' => ['Order number', 'Order date', 'ASIN'],
            'note' => 'Sellerboard › Orders, exported as CSV or XLSX (one row per order line, e.g. the bi-weekly report\'s "C.Profit" tab). Choose the marketplace. Lines are added up per ASIN and day; Units, Sales, Promo, Refunds, Refund cost, Amazon fees, Cost of Goods and Net profit are imported (costs as positive amounts). Ad spend and sessions stored from Scale Insights are kept. Re-importing replaces those columns for the days in the file.',
        ],
        'sellerboard_products' => [
            'label' => 'Sellerboard Products report',
            'types' => ['product_period_report'],
            'header_markers' => ['Start Date', 'End Date', 'ASIN'],
            'note' => 'The Product Performance CSV (Sellerboard › Dashboard › Products): date-range blocks stacked in one file, each opened by a header row with its range ("Aug 2026*" = the whole month). Choose the marketplace. A parent total row (no SKU, or a parent ASIN in the catalog) is skipped and names the parent of the SKU rows below it; SKU rows are summed per ASIN. Each range is spread evenly over its days; where ranges overlap, a day comes from the 1–10 / 11–20 / 21–end block, else the shortest range. Units, Sales, Promo, Ads, Refunds, Refund cost, Amazon fees, Cost of Goods (a positive amount is a credit), Net profit, Estimated payout and Sessions are imported. Re-importing replaces those columns for the days in the file.',
        ],
        'shopify' => [
            'label' => 'Shopify',
            'types' => ['shopify_daily_metrics'],
            'header_markers' => ['Day', 'Total sales'],
            'note' => 'Shopify Analytics report by day (Total sales, Sessions, Orders, Sessions that completed checkout, Gross sales, Discounts, Sessions with cart additions, Returning customers, Gross profit). Re-importing a day replaces it.',
        ],
        'template' => [
            'label' => 'Shopify costs template (filled in by the team)',
            'types' => ['shopify_period_costs'],
            'header_markers' => ['Period start', 'Period end', 'Shopify Sales'],
            'note' => 'The template from Data Feeder › Shopify Financials › Download template, filled in (Excel or Google Sheets) and saved as XLSX or CSV. Rows left without amounts are skipped. Importing a period again replaces it.',
        ],
        'meta_ads' => [
            'label' => 'Meta Ads',
            'types' => ['shopify_period_costs'],
            'header_markers' => [],
            'note' => 'Ads Manager export (Reports › Export table data, CSV or XLSX): one row per reporting period or per day, optionally broken down by ad set or campaign (rows of the same period are added up). Reads Reporting starts / ends, Amount spent, Purchases, Purchases conversion value, Adds to cart, Content views, and Clicks (all) + Impressions, or CPC (all) + CTR (all) to work them out. Importing a period again replaces it.',
        ],
        'generic' => [
            'label' => 'Other / generic CSV or XLSX',
            'types' => ['marketplace_daily_metrics', 'product_daily_metrics', 'marketplace_period_metrics', 'product_costs', 'products', 'shopify_daily_metrics', 'shopify_period_costs'],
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
