<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Tradeaze\DevFixtures\Model\FixtureSpec;
use Tradeaze\DevFixtures\Model\IdempotentPlanner;

class IdempotentPlannerTest extends TestCase
{
    /**
     * @var IdempotentPlanner
     */
    private IdempotentPlanner $planner;

    protected function setUp(): void
    {
        $this->planner = new IdempotentPlanner();
    }

    public function testPlansCreateForEveryProductWhenNoneExist(): void
    {
        $plan = $this->planner->planProducts([]);

        $this->assertCount(count(FixtureSpec::products()), $plan);
        foreach ($plan as $entry) {
            $this->assertSame(IdempotentPlanner::ACTION_CREATE, $entry['action']);
            $this->assertNotEmpty($entry['sku']);
        }
    }

    /**
     * dev-store-smoke.yml re-runs dev/setup.sh to prove idempotence, so a
     * second run must plan no writes whatsoever.
     */
    public function testPlansSkipAndNoWritesWhenEverythingAlreadyMatches(): void
    {
        $plan = $this->planner->planProducts($this->existingMatchingAllSpecs());

        foreach ($plan as $entry) {
            $this->assertSame(IdempotentPlanner::ACTION_SKIP, $entry['action']);
        }
        $this->assertSame([], $this->planner->writeActions($plan), 'A matching store must plan zero writes.');
    }

    /**
     * Magento returns EAV attribute values as strings. If the planner compared
     * strictly it would "diverge" on every run and rewrite every product
     * forever, which would also defeat the idempotence check in CI.
     */
    public function testTreatsStringAttributeValuesFromMagentoAsMatching(): void
    {
        $existing = $this->existingMatchingAllSpecs();
        foreach ($existing as $sku => $fields) {
            // EAV hands back the correct value, but as a string.
            $existing[$sku]['tradeaze_enabled'] = (string) $fields['tradeaze_enabled'];
        }

        $plan = $this->planner->planProducts($existing);

        foreach ($plan as $entry) {
            $this->assertSame(
                IdempotentPlanner::ACTION_SKIP,
                $entry['action'],
                'A numeric string from EAV must compare equal to the int in the spec.'
            );
        }
    }

    /**
     * Asserting the field LIST, not merely the action, pins divergentFields()
     * itself: it must identify exactly what drifted. The writer then reports
     * that list for the source, and it is what makes a skip a genuine no-op
     * rather than an unconditional rewrite.
     */
    public function testPatchesOnlyTheDivergentFields(): void
    {
        $existing = $this->existingMatchingAllSpecs();
        $firstSku = FixtureSpec::products()[0]['sku'];
        $existing[$firstSku]['tradeaze_enabled'] = 0;

        $plan = $this->planner->planProducts($existing);
        $entry = $this->entryFor($plan, $firstSku);

        $this->assertSame(IdempotentPlanner::ACTION_PATCH, $entry['action']);
        $this->assertSame(['tradeaze_enabled'], $entry['fields']);
    }

    public function testPatchesSourceWhenItStillHoldsMagentoPlaceholders(): void
    {
        $entry = $this->planner->planSource([
            'source_code' => 'default',
            'country_id'  => FixtureSpec::PLACEHOLDER_COUNTRY_ID,
            'postcode'    => FixtureSpec::PLACEHOLDER_POSTCODE,
            'street'      => null,
            'city'        => null,
            'region'      => null,
            'region_id'   => null,
            'contact_name' => null,
            'phone'       => null,
            'latitude'    => 0.0,
            'longitude'   => 0.0,
        ]);

        $this->assertSame(IdempotentPlanner::ACTION_PATCH, $entry['action']);
        $this->assertSame(FixtureSpec::comparedSourceFields(), $entry['fields']);
    }

    public function testSkipsSourceWhenTheGbAddressIsAlreadyApplied(): void
    {
        $entry = $this->planner->planSource(FixtureSpec::source());

        $this->assertSame(IdempotentPlanner::ACTION_SKIP, $entry['action']);
        $this->assertSame([], $entry['fields']);
    }

    public function testTreatsNearIdenticalCoordinatesAsMatching(): void
    {
        $existing = FixtureSpec::source();
        // MySQL DECIMAL round-tripping can perturb the final digit.
        $existing['latitude'] = FixtureSpec::source()['latitude'] + 0.0000001;

        $entry = $this->planner->planSource($existing);

        $this->assertSame(IdempotentPlanner::ACTION_SKIP, $entry['action']);
    }

    /**
     * Existing matching all specs
     *
     * @return array
     */
    private function existingMatchingAllSpecs(): array
    {
        $existing = [];
        foreach (FixtureSpec::products() as $p) {
            $existing[$p['sku']] = $p;
        }

        return $existing;
    }

    /**
     * Entry for
     *
     * @param array $plan
     * @param string $sku
     * @return array
     */
    private function entryFor(array $plan, string $sku): array
    {
        foreach ($plan as $entry) {
            if ($entry['sku'] === $sku) {
                return $entry;
            }
        }
        $this->fail("No plan entry for {$sku}");
    }
}
