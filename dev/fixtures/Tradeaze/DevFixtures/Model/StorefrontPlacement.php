<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Model;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Makes the fixture products reachable without typing URLs.
 *
 * The dev store installs no sample data, so out of the box the home page is
 * Magento's placeholder CMS page and there is no navigation at all. This puts
 * the fixtures in a top-menu category and lists them on the home page.
 */
class StorefrontPlacement
{
    /**
     * Build the collaborator
     *
     * @param CategoryFactory $categoryFactory
     * @param CategoryRepositoryInterface $categoryRepository
     * @param CategoryCollectionFactory $categoryCollectionFactory
     * @param CategoryLinkManagementInterface $categoryLinkManagement
     * @param PageRepositoryInterface $pageRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly CategoryFactory $categoryFactory,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly CategoryLinkManagementInterface $categoryLinkManagement,
        private readonly PageRepositoryInterface $pageRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Place every fixture product in the menu category and on the home page
     *
     * @return array Messages describing what was done
     * @throws LocalizedException
     */
    public function apply(): array
    {
        $messages = [];

        $category = $this->findOrCreateCategory();
        $messages[] = sprintf(
            'category "%s" (id %d): in top menu',
            FixtureSpec::CATEGORY_NAME,
            (int) $category->getId()
        );

        $skus = array_column(FixtureSpec::products(), 'sku');
        foreach ($skus as $sku) {
            // Assigned one SKU at a time: assignProductToCategories() replaces
            // a product's whole category set, so batching by category would
            // undo any other assignment a developer had made.
            $this->categoryLinkManagement->assignProductToCategories($sku, [(int) $category->getId()]);
        }
        $messages[] = sprintf('%d fixture products assigned to the category', count($skus));

        $messages[] = $this->updateHomePage((int) $category->getId());

        return $messages;
    }

    /**
     * Find the fixtures category, creating it under the store root if absent
     *
     * @return CategoryInterface
     * @throws LocalizedException
     */
    private function findOrCreateCategory(): CategoryInterface
    {
        $rootId = (int) $this->storeManager->getStore()->getRootCategoryId();

        $collection = $this->categoryCollectionFactory->create();
        $collection->addAttributeToFilter('name', FixtureSpec::CATEGORY_NAME)
            ->addAttributeToFilter('parent_id', $rootId)
            ->setPageSize(1);

        $existing = $collection->getFirstItem();
        if ($existing->getId()) {
            return $this->categoryRepository->get((int) $existing->getId());
        }

        $category = $this->categoryFactory->create();
        $category->setName(FixtureSpec::CATEGORY_NAME);
        $category->setParentId($rootId);
        $category->setIsActive(true);
        $category->setIncludeInMenu(true);
        $category->setData('url_key', 'tradeaze-fixtures');
        $category->setData('display_mode', 'PRODUCTS');
        $category->setData('is_anchor', 0);

        return $this->categoryRepository->save($category);
    }

    /**
     * Replace the placeholder home page with the fixture product grid
     *
     * The plain links are kept alongside the widget on purpose: if the widget
     * fails to render for any reason, the page is still navigable.
     *
     * @param int $categoryId
     * @return string
     * @throws LocalizedException
     */
    private function updateHomePage(int $categoryId): string
    {
        $criteria = $this->searchCriteriaBuilder
            ->addFilter('identifier', FixtureSpec::HOME_PAGE_IDENTIFIER)
            ->setPageSize(1)
            ->create();

        $pages = $this->pageRepository->getList($criteria)->getItems();
        $page = reset($pages);

        if (!$page) {
            return sprintf(
                'home page "%s" not found; skipped',
                FixtureSpec::HOME_PAGE_IDENTIFIER
            );
        }

        $page->setContent($this->homePageContent($categoryId));
        $page->setTitle('Tradeaze Dev Store');
        $page->setPageLayout('1column');
        // Luma's sample-data home page delivers its banners through the page's
        // layout update XML rather than its content, so replacing the content
        // alone leaves them above the fixtures. Harmless on a lean store,
        // where there is no layout XML to clear.
        $page->setLayoutUpdateXml('');
        $this->pageRepository->save($page);

        return 'home page: fixture product grid and links (layout XML cleared)';
    }

    /**
     * Build the home page markup
     *
     * @param int $categoryId
     * @return string
     * @throws LocalizedException
     */
    private function homePageContent(int $categoryId): string
    {
        $links = '';
        foreach (FixtureSpec::products() as $product) {
            $suffix = $product['tradeaze_enabled'] === 1
                ? 'Tradeaze enabled'
                : 'NOT Tradeaze enabled (for mixed-basket tests)';
            $links .= sprintf(
                '<li><a href="%s.html">%s</a> &mdash; <code>%s</code> &mdash; %s</li>' . "\n",
                $product['url_key'],
                $product['name'],
                $product['sku'],
                $suffix
            );
        }

        $widget = '{{widget type="Magento\\CatalogWidget\\Block\\Product\\ProductsList"'
            . ' template="product/widget/content/grid.phtml"'
            . ' anchor_text="" id_path="" show_pager="0" products_count="8"'
            . ' type_name="Catalog Products List"'
            . ' conditions_encoded="' . $this->widgetConditions($categoryId) . '"}}';

        return <<<HTML
<h1>Tradeaze dev store</h1>
<p>Seeded by <code>bin/magento tradeaze:dev:seed</code>. No Luma sample data is
installed, so these fixtures are the whole catalogue.</p>
<h2>Fixture products</h2>
<ul>
{$links}</ul>
<p>Add one to the basket, then on the cart page use <em>Estimate Shipping and
Tax</em> with country <strong>United Kingdom</strong> and a GB postcode to see
Tradeaze rates.</p>
{$widget}
HTML;
    }

    /**
     * Encode the widget rule that selects the fixtures category
     *
     * Magento serialises widget conditions with ^ for {, ` for " and || for
     * backslashes, so the blob has to be assembled rather than written as JSON.
     *
     * @param int $categoryId
     * @return string
     * @throws LocalizedException
     */
    private function widgetConditions(int $categoryId): string
    {
        $combine = 'Magento||CatalogWidget||Model||Rule||Condition||Combine';
        $product = 'Magento||CatalogWidget||Model||Rule||Condition||Product';

        return '^[`1`:^[`type`:`' . $combine . '`,`aggregator`:`all`,`value`:`1`,`new_child`:``^],'
            . '`1--1`:^[`type`:`' . $product . '`,`attribute`:`category_ids`,`operator`:`==`,'
            . '`value`:`' . $categoryId . '`^]^]';
    }
}
