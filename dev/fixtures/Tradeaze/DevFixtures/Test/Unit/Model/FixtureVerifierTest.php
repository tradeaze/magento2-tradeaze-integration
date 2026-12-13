<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Tradeaze\DevFixtures\Model\FixtureSpec;
use Tradeaze\DevFixtures\Model\FixtureVerifier;

class FixtureVerifierTest extends TestCase
{
    /**
     * @var FixtureVerifier
     */
    private FixtureVerifier $verifier;

    protected function setUp(): void
    {
        $this->verifier = new FixtureVerifier();
    }

    public function testReportsNoProblemsWhenTheStoreIsFullySeeded(): void
    {
        $this->assertSame([], $this->verifier->verify($this->healthyState()));
    }

    public function testReportsMissingProductAndNamesTheSku(): void
    {
        $state = $this->healthyState();
        $missing = FixtureSpec::products()[1]['sku'];
        unset($state['products'][$missing], $state['source_items'][$missing]);

        $problems = $this->verifier->verify($state);

        $this->assertNotEmpty($problems);
        $this->assertStringContainsStringIgnoringCase($missing, implode("\n", $problems));
    }

    public function testReportsDivergentTradeazeAttributeAndNamesIt(): void
    {
        $state = $this->healthyState();
        $sku = FixtureSpec::products()[0]['sku'];
        $state['products'][$sku]['tradeaze_enabled'] = 0;

        $problems = implode("\n", $this->verifier->verify($state));

        $this->assertStringContainsString($sku, $problems);
        $this->assertStringContainsString('tradeaze_enabled', $problems);
    }

    public function testReportsBlankSourcePostcodeAndNamesTheField(): void
    {
        $state = $this->healthyState();
        $state['source']['postcode'] = '';

        $problems = implode("\n", $this->verifier->verify($state));

        $this->assertStringContainsString('postcode', $problems);
    }

    /**
     * ClosestSourceResolver catches any exception and returns null, so a
     * missing source/stock link makes the carrier disappear with nothing in
     * the log. The verifier exists to turn that into a loud failure.
     */
    public function testReportsMissingSourceToStockLink(): void
    {
        $state = $this->healthyState();
        $state['stock_source_links'] = [];

        $problems = implode("\n", $this->verifier->verify($state));

        $this->assertStringContainsStringIgnoringCase('stock', $problems);
    }

    public function testReportsMissingSalesChannel(): void
    {
        $state = $this->healthyState();
        $state['sales_channels'] = [];

        $problems = implode("\n", $this->verifier->verify($state));

        $this->assertStringContainsStringIgnoringCase('sales channel', $problems);
    }

    public function testReportsOutOfStockSourceItem(): void
    {
        $state = $this->healthyState();
        $sku = FixtureSpec::products()[2]['sku'];
        $state['source_items'][$sku]['status'] = 0;

        $problems = implode("\n", $this->verifier->verify($state));

        $this->assertStringContainsString($sku, $problems);
        $this->assertStringContainsStringIgnoringCase('stock', $problems);
    }

    public function testReportsZeroQuantitySourceItem(): void
    {
        $state = $this->healthyState();
        $sku = FixtureSpec::products()[0]['sku'];
        $state['source_items'][$sku]['quantity'] = 0;

        $problems = implode("\n", $this->verifier->verify($state));

        $this->assertStringContainsString($sku, $problems);
    }

    public function testCollectsEveryProblemRatherThanStoppingAtTheFirst(): void
    {
        $state = $this->healthyState();
        $state['source']['postcode'] = '';
        $state['sales_channels'] = [];
        unset($state['products'][FixtureSpec::products()[0]['sku']]);

        $this->assertGreaterThanOrEqual(3, count($this->verifier->verify($state)));
    }

    /**
     * Healthy state
     *
     * @return array
     */
    private function healthyState(): array
    {
        $products = [];
        $sourceItems = [];
        foreach (FixtureSpec::products() as $p) {
            $products[$p['sku']] = $p;
            $sourceItems[$p['sku']] = ['quantity' => $p['qty'], 'status' => 1];
        }

        return [
            'source'             => FixtureSpec::source(),
            'products'           => $products,
            'source_items'       => $sourceItems,
            'stock_source_links' => [['stock_id' => 1, 'source_code' => 'default']],
            'sales_channels'     => [['stock_id' => 1, 'type' => 'website', 'code' => 'base']],
        ];
    }
}
