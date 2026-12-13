<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Model;

/**
 * Declarative description of the dev-store fixture data.
 *
 * Pure data with no Magento dependencies, so it can be asserted against the
 * shipped module's category mappings in a plain unit test. SeedRunner turns
 * this into real entities; IdempotentPlanner decides what needs writing.
 */
class FixtureSpec
{
    /**
     * Magento ships the default source with these placeholder values
     * (see InventoryCatalog's CreateDefaultSource setup operation).
     */
    public const PLACEHOLDER_COUNTRY_ID = 'US';
    public const PLACEHOLDER_POSTCODE = '00000';

    /**
     * The pickup source.
     *
     * A real inner-London address: 'E1' is present in the GB GeoNames import
     * and its 2-character outcode is unambiguous under extractOutcode(), which
     * slices off the last 3 characters. Explicit coordinates are set so
     * getLatLngForSource() short-circuits before any GeoNames query.
     *
     * @return array
     */
    public static function source(): array
    {
        return [
            'source_code'  => 'default',
            'street'       => '1 Commercial Street',
            'city'         => 'London',
            'postcode'     => 'E1 6AN',
            'country_id'   => 'GB',
            'region'       => 'Greater London',
            'region_id'    => null,
            'contact_name' => 'Dev Warehouse',
            'phone'        => '02071234567',
            'latitude'     => 51.5155,
            'longitude'    => -0.0722,
        ];
    }

    /**
     * The seeded products.
     *
     * Three Tradeaze-enabled simple products spanning distinct size/weight
     * categories (a box, a heavy bag, an oversized sheet), plus one that is
     * not enabled. The category values must be exact keys in the module's
     * mapping arrays — see FixtureSpecTest.
     *
     * @return array
     */
    public static function products(): array
    {
        return [
            [
                'sku'                      => 'TRADEAZE-TEST-01',
                'name'                     => 'Tradeaze Test Product 01 (Medium Box)',
                'url_key'                  => 'tradeaze-test-01',
                'type_id'                  => 'simple',
                'status'                   => 1,
                'visibility'               => 4,
                'price'                    => 19.99,
                'weight'                   => 2.0,
                'qty'                      => 100,
                'tradeaze_enabled'         => 1,
                'tradeaze_size_category'   => 'size_medium_box',
                'tradeaze_weight_category' => 'weight_5',
            ],
            [
                'sku'                      => 'TRADEAZE-TEST-02',
                'name'                     => 'Tradeaze Test Product 02 (Trade Bag)',
                'url_key'                  => 'tradeaze-test-02',
                'type_id'                  => 'simple',
                'status'                   => 1,
                'visibility'               => 4,
                'price'                    => 8.50,
                'weight'                   => 25.0,
                'qty'                      => 100,
                'tradeaze_enabled'         => 1,
                'tradeaze_size_category'   => 'size_trade_bag',
                'tradeaze_weight_category' => 'weight_25',
            ],
            [
                'sku'                      => 'TRADEAZE-TEST-03',
                'name'                     => 'Tradeaze Test Product 03 (Sheet 2400x1200)',
                'url_key'                  => 'tradeaze-test-03',
                'type_id'                  => 'simple',
                'status'                   => 1,
                'visibility'               => 4,
                'price'                    => 34.00,
                'weight'                   => 18.0,
                'qty'                      => 100,
                'tradeaze_enabled'         => 1,
                'tradeaze_size_category'   => 'size_sheet_2400x1200',
                'tradeaze_weight_category' => 'weight_25',
            ],
            [
                // Deliberately NOT Tradeaze-enabled, and otherwise identical
                // in shape to the others. canSendToTradeaze() rejects a whole
                // basket if any simple item is ineligible, so this exists to
                // test that a mixed basket is offered no Tradeaze method.
                'sku'                      => 'TRADEAZE-TEST-04-INELIGIBLE',
                'name'                     => 'Tradeaze Test Product 04 (Not Tradeaze Enabled)',
                'url_key'                  => 'tradeaze-test-04-ineligible',
                'type_id'                  => 'simple',
                'status'                   => 1,
                'visibility'               => 4,
                'price'                    => 4.25,
                'weight'                   => 1.0,
                'qty'                      => 100,
                'tradeaze_enabled'         => 0,
                'tradeaze_size_category'   => 'size_small_box',
                'tradeaze_weight_category' => 'weight_1',
            ],
        ];
    }

    /**
     * Name of the category the fixtures are placed in
     *
     * Shown in the top menu so the fixtures are reachable without typing URLs.
     */
    public const CATEGORY_NAME = 'Tradeaze Fixtures';

    /**
     * Identifier of the CMS page used as the storefront home page
     */
    public const HOME_PAGE_IDENTIFIER = 'home';

    /**
     * Product attribute codes the planner compares.
     *
     * These decide whether an existing product is CREATE, PATCH or SKIP.
     *
     * @return array
     */
    public static function comparedProductFields(): array
    {
        return ['tradeaze_enabled', 'tradeaze_size_category', 'tradeaze_weight_category'];
    }

    /**
     * Source fields the planner compares.
     *
     * @return array
     */
    public static function comparedSourceFields(): array
    {
        return [
            'street', 'city', 'postcode', 'country_id', 'region',
            'contact_name', 'phone', 'latitude', 'longitude',
        ];
    }
}
