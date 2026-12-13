<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Model;

/**
 * Answers one question: does the store actually hold the fixture state the
 * Tradeaze carrier needs in order to function?
 *
 * This is the assertion `bin/magento tradeaze:dev:seed --verify` reports on,
 * and the one CI keys off. It deliberately checks the preconditions that
 * otherwise fail silently: ClosestSourceResolver swallows every exception and
 * returns null, and the carrier turns any failure into "no shipping method",
 * so a broken fixture set is indistinguishable from a store with Tradeaze
 * simply switched off.
 *
 * Pure: SeedRunner loads the state through repositories and hands it here.
 */
class FixtureVerifier
{
    /**
     * Verify
     *
     * @param array $state
     * @return array Human-readable problems; empty means healthy.
     */
    public function verify(array $state): array
    {
        return array_merge(
            $this->verifySource($state['source'] ?? null),
            $this->verifyProducts($state['products'] ?? []),
            $this->verifySourceItems($state['source_items'] ?? []),
            $this->verifyStockWiring(
                $state['stock_source_links'] ?? [],
                $state['sales_channels'] ?? []
            )
        );
    }

    /**
     * Verify source
     *
     * @param array|null $source
     * @return array
     */
    private function verifySource(?array $source): array
    {
        $spec = FixtureSpec::source();
        $code = $spec['source_code'];

        if ($source === null) {
            return ["Inventory source '{$code}' does not exist."];
        }

        $problems = [];
        foreach (FixtureSpec::comparedSourceFields() as $field) {
            $value = $source[$field] ?? null;
            if ($value === null || $value === '' || $value === 0.0) {
                $problems[] = "Inventory source '{$code}' has no {$field}; "
                    . 'getPickUpDetails() would send an empty value to the Tradeaze API.';
            }
        }

        if (($source['country_id'] ?? null) === FixtureSpec::PLACEHOLDER_COUNTRY_ID) {
            $problems[] = "Inventory source '{$code}' still has Magento's placeholder country "
                . FixtureSpec::PLACEHOLDER_COUNTRY_ID . '; the Tradeaze carrier is restricted to GB.';
        }

        return $problems;
    }

    /**
     * Verify products
     *
     * @param array $products
     * @return array
     */
    private function verifyProducts(array $products): array
    {
        $problems = [];

        foreach (FixtureSpec::products() as $spec) {
            $sku = $spec['sku'];

            if (!isset($products[$sku])) {
                $problems[] = "Product '{$sku}' does not exist.";
                continue;
            }

            foreach (FixtureSpec::comparedProductFields() as $field) {
                $expected = (string) $spec[$field];
                $actual = (string) ($products[$sku][$field] ?? '');
                if ($expected !== $actual) {
                    $problems[] = "Product '{$sku}' has {$field}='{$actual}', expected '{$expected}'; "
                        . 'isTradeazeProduct() would reject it.';
                }
            }
        }

        return $problems;
    }

    /**
     * Verify source items
     *
     * @param array $sourceItems
     * @return array
     */
    private function verifySourceItems(array $sourceItems): array
    {
        $problems = [];
        $code = FixtureSpec::source()['source_code'];

        foreach (FixtureSpec::products() as $spec) {
            $sku = $spec['sku'];
            $item = $sourceItems[$sku] ?? null;

            if ($item === null) {
                $problems[] = "Product '{$sku}' has no source item on '{$code}', so no source can fulfil it "
                    . 'and ClosestSourceResolver returns null.';
                continue;
            }

            if ((int) ($item['status'] ?? 0) !== 1) {
                $problems[] = "Product '{$sku}' is out of stock on source '{$code}'.";
            }

            if ((float) ($item['quantity'] ?? 0) < 1.0) {
                $problems[] = "Product '{$sku}' has quantity {$item['quantity']} on source '{$code}'; "
                    . 'needs at least 1.';
            }
        }

        return $problems;
    }

    /**
     * Verify stock wiring
     *
     * @param array $links
     * @param array $salesChannels
     * @return array
     */
    private function verifyStockWiring(array $links, array $salesChannels): array
    {
        $problems = [];
        $code = FixtureSpec::source()['source_code'];

        $linked = array_filter($links, static fn (array $l): bool => ($l['source_code'] ?? null) === $code);
        if ($linked === []) {
            $problems[] = "Source '{$code}' is not linked to any stock, so "
                . 'GetSourcesAssignedToStockOrderedByPriority returns nothing for the website.';
        }

        if ($salesChannels === []) {
            $problems[] = 'No sales channel is assigned to any stock, so StockByWebsiteIdResolver '
                . 'cannot resolve a stock for the website.';
        }

        return $problems;
    }
}
