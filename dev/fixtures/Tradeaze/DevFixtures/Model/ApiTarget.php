<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Tradeaze\ApiIntegration\Helper\Config as TradeazeConfig;
use Tradeaze\DevFixtures\Http\MockRewritingClient;

/**
 * Reports which API the store is actually talking to.
 *
 * The mock rewrite swaps the host inside a Guzzle middleware, so nothing else
 * shows that a store is pointed at the mock. Printed on every seed and every
 * --verify.
 */
class ApiTarget
{
    /**
     * Build the reporter
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param TradeazeConfig $tradeazeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly TradeazeConfig $tradeazeConfig
    ) {
    }

    /**
     * One line describing where Tradeaze requests will actually go
     *
     * @return string
     */
    public function describe(): string
    {
        $mock = trim((string) $this->scopeConfig->getValue(MockRewritingClient::XML_PATH_MOCK_URL));
        $real = $this->tradeazeConfig->getApiUrl();

        if ($mock !== '') {
            return sprintf(
                'MOCK — *.tradeaze.app requests are rewritten to %s (without it: %s). '
                . 'Clear tradeaze_dev/mock/url to use the real API.',
                $mock,
                $real
            );
        }

        if (!$this->tradeazeConfig->isEnabled()) {
            return sprintf(
                'REAL API %s — but the integration is disabled (enabled flag off, or no API token), '
                . 'so the carrier will offer no shipping methods.',
                $real
            );
        }

        return sprintf('REAL API %s — live requests, using the configured API token.', $real);
    }
}
