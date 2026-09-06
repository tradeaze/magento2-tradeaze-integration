<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tradeaze\ApiIntegration\Model\Product\Attribute\Source\TradeazeSizeCategory;
use Tradeaze\ApiIntegration\Model\Product\Attribute\Source\TradeazeWeightCategory;
use Tradeaze\DevFixtures\Model\FixtureSpec;

class FixtureSpecTest extends TestCase
{
    /**
     * TradeazeSizeCategory::getTradeazeSizeMappingFromCategory() indexes its mapping array with no isset() guard, so a
     * category key that is not an exact match is a TypeError at quote time —
     * not a graceful "not a Tradeaze product". A typo in the fixture data
     * would make the carrier vanish from checkout with no obvious cause.
     */
    public function testProductSpecsUseSizeCategoryKeysThatExistInTheModule(): void
    {
        $valid = array_keys($this->moduleMapping(TradeazeSizeCategory::class, 'TRADEAZE_SIZE_CATEGORY_MAPPING'));

        $this->assertNotEmpty($valid, 'Could not read the size category mapping from the module.');

        foreach (FixtureSpec::products() as $product) {
            $this->assertContains(
                $product['tradeaze_size_category'],
                $valid,
                "Size category '{$product['tradeaze_size_category']}' on {$product['sku']} is not a key in "
                . 'TradeazeSizeCategory::TRADEAZE_SIZE_CATEGORY_MAPPING.'
            );
        }
    }

    public function testProductSpecsUseWeightCategoryKeysThatExistInTheModule(): void
    {
        $valid = array_keys($this->moduleMapping(TradeazeWeightCategory::class, 'TRADEAZE_WEIGHT_CATEGORY_MAPPING'));

        $this->assertNotEmpty($valid, 'Could not read the weight category mapping from the module.');

        foreach (FixtureSpec::products() as $product) {
            $this->assertContains(
                $product['tradeaze_weight_category'],
                $valid,
                "Weight category '{$product['tradeaze_weight_category']}' on {$product['sku']} is not a key in "
                . 'TradeazeWeightCategory::TRADEAZE_WEIGHT_CATEGORY_MAPPING.'
            );
        }
    }

    public function testEveryProductSpecHasTheFieldsTheSeederNeeds(): void
    {
        $products = FixtureSpec::products();
        $this->assertCount(4, $products);

        foreach ($products as $p) {
            $this->assertNotEmpty($p['sku']);
            $this->assertNotEmpty($p['name']);
            $this->assertNotEmpty($p['url_key']);
            $this->assertSame('simple', $p['type_id'], 'Only simple products reach the Tradeaze quote builder.');
            $this->assertSame(1, $p['status']);
            $this->assertSame(4, $p['visibility'], 'Visibility must be Catalog, Search to be reachable.');
            $this->assertGreaterThan(0, $p['price']);
            $this->assertGreaterThan(0, $p['weight'], 'A simple product with no weight is treated as virtual.');
            $this->assertGreaterThan(0, $p['qty']);
            $this->assertContains($p['tradeaze_enabled'], [0, 1]);
        }
    }

    /**
     * The store installs no Luma sample data, so the fixtures have to
     * supply their own ineligible product. canSendToTradeaze() rejects the
     * whole basket if any simple item is not a Tradeaze product, and without
     * an ineligible fixture there is no way to test that.
     */
    public function testExactlyOneProductIsDeliberatelyIneligible(): void
    {
        $enabled = array_column(FixtureSpec::products(), 'tradeaze_enabled');

        $this->assertSame(3, count(array_filter($enabled)), 'Expected three Tradeaze-enabled fixtures.');
        $this->assertSame(1, count($enabled) - count(array_filter($enabled)), 'Expected one ineligible fixture.');
    }

    /**
     * The ineligible product must differ from the others ONLY by the flag, so
     * a failing mixed-basket test cannot be blamed on missing dimensions.
     */
    public function testTheIneligibleProductStillCarriesSizeAndWeightCategories(): void
    {
        $ineligible = array_values(array_filter(
            FixtureSpec::products(),
            static fn (array $p): bool => $p['tradeaze_enabled'] === 0
        ));

        $this->assertCount(1, $ineligible);
        $this->assertNotEmpty($ineligible[0]['tradeaze_size_category']);
        $this->assertNotEmpty($ineligible[0]['tradeaze_weight_category']);
    }

    public function testProductSkusAndUrlKeysAreUnique(): void
    {
        $skus = array_column(FixtureSpec::products(), 'sku');
        $urlKeys = array_column(FixtureSpec::products(), 'url_key');

        $this->assertSame($skus, array_unique($skus), 'Duplicate SKUs would collide on save.');
        $this->assertSame(
            $urlKeys,
            array_unique($urlKeys),
            'A duplicate url_key throws "URL key for specified store already exists".'
        );
    }

    /**
     * getPickUpDetails() casts every one of these into the Tradeaze payload,
     * and getPickUpPostcode() feeds the quote request directly. Magento ships
     * the default source as country US / postcode 00000 with the rest NULL,
     * which yields a structurally valid payload full of empty strings.
     */
    public function testSourceSpecIsACompleteGbAddress(): void
    {
        $s = FixtureSpec::source();

        $this->assertSame('default', $s['source_code']);
        $this->assertSame('GB', $s['country_id']);
        $this->assertNotEmpty($s['street']);
        $this->assertNotEmpty($s['city']);
        $this->assertNotEmpty($s['contact_name']);
        $this->assertNotEmpty($s['phone']);
        $this->assertNotEmpty($s['region']);
        $this->assertNull($s['region_id'], 'GB has no directory_country_region rows, so region_id must be null.');
        $this->assertNotSame(0.0, $s['latitude'], 'Non-zero coords short-circuit the GeoNames lookup.');
        $this->assertNotSame(0.0, $s['longitude']);
    }

    public function testSourcePostcodeIsAWellFormedUkPostcode(): void
    {
        $postcode = FixtureSpec::source()['postcode'];

        $this->assertMatchesRegularExpression(
            '/^[A-Z]{1,2}[0-9][A-Z0-9]?\s[0-9][A-Z]{2}$/',
            $postcode,
            'extractOutcode() slices the last 3 characters, so a malformed postcode yields a bogus outcode.'
        );
    }

    /**
     * Read a protected mapping constant out of the shipped module.
     *
     * @param class-string $class
     * @param string $constant
     * @return array
     */
    private function moduleMapping(string $class, string $constant): array
    {
        $value = (new ReflectionClass($class))->getConstant($constant);

        return is_array($value) ? $value : [];
    }
}
