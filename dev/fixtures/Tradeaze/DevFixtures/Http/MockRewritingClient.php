<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Http;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Redirects Tradeaze API calls to a local mock, for dev and CI only.
 *
 * Helper\Config::getApiUrl() returns one of two hardcoded constants, so there
 * is no configuration seam for pointing the module at a stand-in API. This
 * subclass is injected into the module's own ClientAbstract (see etc/di.xml),
 * so the dev store can target a mock without changing any shipped code.
 *
 * Enable with:
 *   bin/magento config:set tradeaze_dev/mock/url http://tradeaze-mock
 *   bin/magento cache:flush
 * Disable by setting it back to an empty value.
 *
 * The target is read per request, and only hosts under tradeaze.app are
 * rewritten — every other Guzzle consumer in the store is untouched.
 */
class MockRewritingClient extends Client
{
    public const XML_PATH_MOCK_URL = 'tradeaze_dev/mock/url';

    private const TRADEAZE_HOST = 'tradeaze.app';

    /**
     * Build the client with the rewriting middleware installed.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param array $config
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        array $config = []
    ) {
        $stack = $config['handler'] ?? HandlerStack::create();
        $stack->push(Middleware::mapRequest($this->rewriteTradeazeHost()));
        $config['handler'] = $stack;

        parent::__construct($config);
    }

    /**
     * Is this host Tradeaze's, rather than one that merely ends the same way
     *
     * A bare suffix test would also match a lookalike such as
     * "evil-nottradeaze.app".
     *
     * @param string $host
     * @return bool
     */
    private function isTradeazeHost(string $host): bool
    {
        return $host === self::TRADEAZE_HOST
            || str_ends_with($host, '.' . self::TRADEAZE_HOST);
    }

    /**
     * Middleware that swaps the scheme, host and port of Tradeaze requests.
     *
     * @return callable
     */
    private function rewriteTradeazeHost(): callable
    {
        return function (RequestInterface $request): RequestInterface {
            $target = trim((string) $this->scopeConfig->getValue(self::XML_PATH_MOCK_URL));
            if ($target === '') {
                return $request;
            }

            $uri = $request->getUri();
            if (!$this->isTradeazeHost($uri->getHost())) {
                return $request;
            }

            $mock = new Uri($target);

            return $request->withUri(
                $uri->withScheme($mock->getScheme() ?: 'http')
                    ->withHost($mock->getHost())
                    ->withPort($mock->getPort())
            );
        };
    }
}
