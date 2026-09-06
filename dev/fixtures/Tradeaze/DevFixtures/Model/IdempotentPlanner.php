<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Model;

/**
 * Decides, for the current state of the store, which fixture entities need
 * creating, which need patching, and which are already correct.
 *
 * Pure: it takes plain arrays describing what exists and returns a plan. All
 * repository access lives in SeedRunner, which executes the plan.
 */
class IdempotentPlanner
{
    public const ACTION_CREATE = 'create';
    public const ACTION_PATCH = 'patch';
    public const ACTION_SKIP = 'skip';

    /**
     * Tolerance for latitude/longitude comparison. Coordinates round-trip
     * through a DECIMAL column, so an exact float match is not reliable.
     */
    private const COORDINATE_EPSILON = 0.00001;

    /**
     * Plan the product fixtures.
     *
     * @param array $existing sku => attribute values
     * @return array
     */
    public function planProducts(array $existing): array
    {
        $plan = [];

        foreach (FixtureSpec::products() as $spec) {
            $sku = $spec['sku'];

            if (!isset($existing[$sku])) {
                $plan[] = [
                    'action' => self::ACTION_CREATE,
                    'sku'    => $sku,
                    'fields' => FixtureSpec::comparedProductFields(),
                    'spec'   => $spec,
                ];
                continue;
            }

            $divergent = $this->divergentFields(
                $spec,
                $existing[$sku],
                FixtureSpec::comparedProductFields()
            );

            $plan[] = [
                'action' => $divergent === [] ? self::ACTION_SKIP : self::ACTION_PATCH,
                'sku'    => $sku,
                'fields' => $divergent,
                'spec'   => $spec,
            ];
        }

        return $plan;
    }

    /**
     * Plan the pickup source.
     *
     * The default source always exists, so this is only ever patch or skip.
     *
     * @param array|null $existing
     * @return array
     */
    public function planSource(?array $existing): array
    {
        $spec = FixtureSpec::source();

        if ($existing === null) {
            return [
                'action'      => self::ACTION_PATCH,
                'source_code' => $spec['source_code'],
                'fields'      => FixtureSpec::comparedSourceFields(),
                'spec'        => $spec,
            ];
        }

        $divergent = $this->divergentFields($spec, $existing, FixtureSpec::comparedSourceFields());

        return [
            'action'      => $divergent === [] ? self::ACTION_SKIP : self::ACTION_PATCH,
            'source_code' => $spec['source_code'],
            'fields'      => $divergent,
            'spec'        => $spec,
        ];
    }

    /**
     * Reduce a plan to only the entries that write.
     *
     * @param array $plan
     * @return array
     */
    public function writeActions(array $plan): array
    {
        return array_values(
            array_filter($plan, static fn (array $entry): bool => $entry['action'] !== self::ACTION_SKIP)
        );
    }

    /**
     * Which of $fields differ between the spec and what the store holds.
     *
     * @param array $spec
     * @param array $existing
     * @param array $fields
     * @return array
     */
    private function divergentFields(array $spec, array $existing, array $fields): array
    {
        $divergent = [];

        foreach ($fields as $field) {
            if (!$this->valuesMatch($spec[$field] ?? null, $existing[$field] ?? null)) {
                $divergent[] = $field;
            }
        }

        return $divergent;
    }

    /**
     * Compare a spec value against a stored one.
     *
     * Values arriving from EAV and from DECIMAL columns are strings, so a
     * strict comparison would report every field as divergent on every run.
     *
     * @param mixed $expected
     * @param mixed $actual
     * @return bool
     */
    private function valuesMatch(mixed $expected, mixed $actual): bool
    {
        if ($expected === null) {
            return $actual === null || $actual === '';
        }

        if ($actual === null) {
            return false;
        }

        if (is_float($expected)) {
            return abs($expected - (float) $actual) < self::COORDINATE_EPSILON;
        }

        return (string) $expected === (string) $actual;
    }
}
