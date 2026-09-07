<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Model;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\GetSourcesAssignedToStockOrderedByPriorityInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Applies and verifies the Tradeaze dev fixtures.
 *
 * Injected into SeedCommand as a Proxy so none of these dependencies are built
 * when bin/magento starts — see etc/di.xml for why that matters.
 */
class SeedRunner
{
    /**
     * Indexers that must be refreshed for seeded products to be salable and
     * findable, plus the category index for the fixtures category.
     */
    private const INDEXERS = [
        'inventory',
        'cataloginventory_stock',
        'catalog_product_price',
        'catalogsearch_fulltext',
        'catalog_category_product',
    ];

    /**
     * Build the runner
     *
     * @param SourceRepositoryInterface $sourceRepository
     * @param ProductRepositoryInterface $productRepository
     * @param ProductInterfaceFactory $productFactory
     * @param SourceItemInterfaceFactory $sourceItemFactory
     * @param SourceItemsSaveInterface $sourceItemsSave
     * @param GetSourceItemsBySkuInterface $getSourceItemsBySku
     * @param GetSourcesAssignedToStockOrderedByPriorityInterface $getSourcesByPriority
     * @param StockByWebsiteIdResolverInterface $stockByWebsiteIdResolver
     * @param StoreManagerInterface $storeManager
     * @param EavConfig $eavConfig
     * @param IndexerRegistry $indexerRegistry
     * @param State $appState
     * @param ApiTarget $apiTarget
     * @param IdempotentPlanner $planner
     * @param FixtureVerifier $verifier
     * @param StorefrontPlacement $storefrontPlacement
     */
    public function __construct(
        private readonly SourceRepositoryInterface $sourceRepository,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductInterfaceFactory $productFactory,
        private readonly SourceItemInterfaceFactory $sourceItemFactory,
        private readonly SourceItemsSaveInterface $sourceItemsSave,
        private readonly GetSourceItemsBySkuInterface $getSourceItemsBySku,
        private readonly GetSourcesAssignedToStockOrderedByPriorityInterface $getSourcesByPriority,
        private readonly StockByWebsiteIdResolverInterface $stockByWebsiteIdResolver,
        private readonly StoreManagerInterface $storeManager,
        private readonly EavConfig $eavConfig,
        private readonly IndexerRegistry $indexerRegistry,
        private readonly State $appState,
        private readonly ApiTarget $apiTarget,
        private readonly IdempotentPlanner $planner,
        private readonly FixtureVerifier $verifier,
        private readonly StorefrontPlacement $storefrontPlacement
    ) {
    }

    /**
     * Run as the admin area, scoped to the default store view
     *
     * Product save triggers URL rewrite generation and indexer hooks that
     * resolve store-scoped config, and a CLI process starts in the admin
     * store (website 0) where StockByWebsiteIdResolver cannot resolve a stock.
     *
     * @return void
     */
    public function prepareAreaAndScope(): void
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException) {
            // Already set by the CLI for this command; nothing to do.
        }

        $defaultStore = $this->storeManager->getDefaultStoreView();
        if ($defaultStore !== null) {
            $this->storeManager->setCurrentStore($defaultStore);
        }
    }

    /**
     * Write whatever the planner says is missing or wrong
     *
     * @param callable $log
     * @return void
     * @throws LocalizedException
     */
    public function applyPlan(callable $log): void
    {
        $sourcePlan = $this->planner->planSource($this->loadSource());
        if ($sourcePlan['action'] !== IdempotentPlanner::ACTION_SKIP) {
            $this->writeSource($sourcePlan['fields']);
            $log(
                sprintf('  source "%s": patched %s', $sourcePlan['source_code'], implode(', ', $sourcePlan['fields']))
            );
        } else {
            $log(sprintf('  source "%s": already correct', $sourcePlan['source_code']));
        }

        foreach ($this->planner->planProducts($this->loadProducts()) as $entry) {
            if ($entry['action'] === IdempotentPlanner::ACTION_SKIP) {
                $log("  product {$entry['sku']}: already correct");
                continue;
            }

            $this->writeProduct($entry['spec'], $entry['action'] === IdempotentPlanner::ACTION_CREATE);
            $this->writeSourceItem($entry['spec']);
            $log("  product {$entry['sku']}: {$entry['action']}");
        }

        // Runs every time, not only when products changed: the category and
        // home page can be edited or removed independently of the products.
        foreach ($this->storefrontPlacement->apply() as $message) {
            $log("  {$message}");
        }

        $this->reindex($log);
    }

    /**
     * Patch the pickup source.
     *
     * MSI's SourceInterface setters return void rather than $this, so these
     * calls must not be chained.
     *
     * @param array $fields
     * @return void
     * @throws LocalizedException
     */
    private function writeSource(array $fields): void
    {
        $spec = FixtureSpec::source();
        $source = $this->sourceRepository->get($spec['source_code']);

        $setters = [
            'street'       => 'setStreet',
            'city'         => 'setCity',
            'postcode'     => 'setPostcode',
            'country_id'   => 'setCountryId',
            'region'       => 'setRegion',
            'contact_name' => 'setContactName',
            'phone'        => 'setPhone',
            'latitude'     => 'setLatitude',
            'longitude'    => 'setLongitude',
        ];

        foreach ($fields as $field) {
            if (isset($setters[$field])) {
                $source->{$setters[$field]}($spec[$field]);
            }
        }

        // GB has no directory_country_region rows, so a stale US region_id
        // must be cleared alongside the country change.
        $source->setRegionId($spec['region_id']);

        $this->sourceRepository->save($source);
    }

    /**
     * Create or patch one fixture product.
     *
     * Calling setWebsiteIds() alone is sufficient to create the
     * catalog_product_website row; no separate ProductWebsiteLinkRepository
     * call is needed.
     *
     * @param array $spec
     * @param bool $create
     * @return void
     * @throws LocalizedException
     */
    private function writeProduct(array $spec, bool $create): void
    {
        if ($create) {
            /** @var Product $product */
            $product = $this->productFactory->create();
            $product->setSku($spec['sku']);
            $product->setName($spec['name']);
            $product->setUrlKey($spec['url_key']);
            $product->setTypeId($spec['type_id']);
            $product->setAttributeSetId(
                (int) $this->eavConfig->getEntityType(Product::ENTITY)->getDefaultAttributeSetId()
            );
            $product->setStatus($spec['status']);
            $product->setVisibility($spec['visibility']);
            $product->setPrice($spec['price']);
            $product->setWeight($spec['weight']);
            $product->setWebsiteIds([(int) $this->storeManager->getStore()->getWebsiteId()]);
        } else {
            /** @var Product $product */
            $product = $this->productRepository->get($spec['sku']);
        }

        foreach (FixtureSpec::comparedProductFields() as $field) {
            $product->setData($field, $spec[$field]);
        }

        $this->productRepository->save($product);
    }

    /**
     * Write the source item.
     *
     * SourceItemsSaveInterface is the MSI-correct path; the legacy
     * cataloginventory_stock_item row is written for the default source by
     * InventoryCatalog's own plugin, so the deprecated stock_item extension
     * attribute is deliberately not used. Setters return void here too.
     *
     * @param array $spec
     * @return void
     * @throws LocalizedException
     */
    private function writeSourceItem(array $spec): void
    {
        /** @var SourceItemInterface $sourceItem */
        $sourceItem = $this->sourceItemFactory->create();
        $sourceItem->setSourceCode(FixtureSpec::source()['source_code']);
        $sourceItem->setSku($spec['sku']);
        $sourceItem->setQuantity((float) $spec['qty']);
        $sourceItem->setStatus(SourceItemInterface::STATUS_IN_STOCK);

        $this->sourceItemsSave->execute([$sourceItem]);
    }

    /**
     * Refresh the indexers the seeded products depend on.
     *
     * The inventory index's mview subscribes only to inventory_source_item,
     * so stock and link changes need an explicit reindex.
     *
     * @param callable $log
     * @return void
     */
    private function reindex(callable $log): void
    {
        foreach (self::INDEXERS as $indexerId) {
            $this->indexerRegistry->get($indexerId)->reindexAll();
        }
        $log('  reindexed: ' . implode(', ', self::INDEXERS));
    }

    /**
     * Describe which API the store will actually talk to
     *
     * @return string
     */
    public function describeApiTarget(): string
    {
        return $this->apiTarget->describe();
    }

    /**
     * Verify the fixture state and return any problems
     *
     * @return array
     * @throws LocalizedException
     */
    public function verify(): array
    {
        return $this->verifier->verify($this->loadState());
    }

    /**
     * Load everything the verifier needs to judge the store
     *
     * @return array
     */
    private function loadState(): array
    {
        return [
            'source'             => $this->loadSource(),
            'products'           => $this->loadProducts(),
            'source_items'       => $this->loadSourceItems(),
            'stock_source_links' => $this->loadStockSourceLinks(),
            'sales_channels'     => $this->loadSalesChannels(),
        ];
    }

    /**
     * Load source
     *
     * @return array|null
     */
    private function loadSource(): ?array
    {
        try {
            $source = $this->sourceRepository->get(FixtureSpec::source()['source_code']);
        } catch (NoSuchEntityException) {
            return null;
        }

        return [
            'source_code'  => $source->getSourceCode(),
            'street'       => $source->getStreet(),
            'city'         => $source->getCity(),
            'postcode'     => $source->getPostcode(),
            'country_id'   => $source->getCountryId(),
            'region'       => $source->getRegion(),
            'region_id'    => $source->getRegionId(),
            'contact_name' => $source->getContactName(),
            'phone'        => $source->getPhone(),
            'latitude'     => (float) $source->getLatitude(),
            'longitude'    => (float) $source->getLongitude(),
        ];
    }

    /**
     * Load products
     *
     * @return array
     */
    private function loadProducts(): array
    {
        $loaded = [];

        foreach (FixtureSpec::products() as $spec) {
            try {
                $product = $this->productRepository->get($spec['sku'], false, null, true);
            } catch (NoSuchEntityException) {
                continue;
            }

            $values = ['sku' => $product->getSku()];
            foreach (FixtureSpec::comparedProductFields() as $field) {
                $values[$field] = $product->getData($field);
            }
            $loaded[$spec['sku']] = $values;
        }

        return $loaded;
    }

    /**
     * Load source items
     *
     * @return array
     */
    private function loadSourceItems(): array
    {
        $code = FixtureSpec::source()['source_code'];
        $items = [];

        foreach (FixtureSpec::products() as $spec) {
            foreach ($this->getSourceItemsBySku->execute($spec['sku']) as $sourceItem) {
                if ($sourceItem->getSourceCode() === $code) {
                    $items[$spec['sku']] = [
                        'quantity' => (float) $sourceItem->getQuantity(),
                        'status'   => (int) $sourceItem->getStatus(),
                    ];
                }
            }
        }

        return $items;
    }

    /**
     * Load the source-to-stock links for the current website.
     *
     * Derived the same way ClosestSourceResolver derives them, so a missing
     * link surfaces here rather than as a silent null at quote time.
     *
     * @return array
     */
    private function loadStockSourceLinks(): array
    {
        try {
            $stock = $this->stockByWebsiteIdResolver->execute(
                (int) $this->storeManager->getStore()->getWebsiteId()
            );
            $sources = $this->getSourcesByPriority->execute((int) $stock->getStockId());
        } catch (LocalizedException) {
            return [];
        }

        $links = [];
        foreach ($sources as $source) {
            $links[] = ['stock_id' => (int) $stock->getStockId(), 'source_code' => $source->getSourceCode()];
        }

        return $links;
    }

    /**
     * Load sales channels
     *
     * @return array
     */
    private function loadSalesChannels(): array
    {
        try {
            $stock = $this->stockByWebsiteIdResolver->execute(
                (int) $this->storeManager->getStore()->getWebsiteId()
            );
        } catch (LocalizedException) {
            return [];
        }

        $extension = $stock->getExtensionAttributes();
        $channels = $extension === null ? [] : ($extension->getSalesChannels() ?? []);

        $result = [];
        foreach ($channels as $channel) {
            $result[] = [
                'stock_id' => (int) $stock->getStockId(),
                'type'     => $channel->getType(),
                'code'     => $channel->getCode(),
            ];
        }

        return $result;
    }
}
