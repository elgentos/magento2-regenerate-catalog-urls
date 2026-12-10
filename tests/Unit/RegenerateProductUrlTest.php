<?php

declare(strict_types=1);

namespace Elgentos\RegenerateCatalogUrls\Tests\Unit;

use ArrayIterator;
use Elgentos\RegenerateCatalogUrls\Controller\Adminhtml\Action\Product as ProductAction;
use Elgentos\RegenerateCatalogUrls\Service\RegenerateProductUrl;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogUrlRewrite\Model\ProductUrlRewriteGenerator;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Component\MassAction\Filter;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use PHPUnit\Framework\TestCase;

class RegenerateProductUrlTest extends TestCase
{
    public function testZeroRegeneratesAllViews(): void
    {
        $this->runRegeneration(0, [1, 2]);
    }

    public function testNullRegeneratesAllViews(): void
    {
        $this->runRegeneration(null, [1, 2]);
    }

    public function testPositiveIdRegeneratesOnlySelectedView(): void
    {
        $this->runRegeneration(2, [2]);
    }

    public function testGridWithoutScopeRegeneratesAllViews(): void
    {
        $this->runRegeneration(0, [1, 2], []);
    }

    public function testGridZeroScopeRegeneratesAllViews(): void
    {
        $this->runRegeneration(0, [1, 2], ['store' => '0']);
    }

    public function testGridPositiveScopeRegeneratesOnlySelectedView(): void
    {
        $this->runRegeneration(2, [2], ['store' => '2']);
    }

    public function testGridZeroFilterOverridesPositiveScope(): void
    {
        $this->runRegeneration(0, [1, 2], ['store' => '2', 'filters' => ['store_id' => '0']]);
    }

    public function testGridPositiveFilterOverridesZeroScope(): void
    {
        $this->runRegeneration(2, [2], ['store' => '0', 'filters' => ['store_id' => '2']]);
    }

    public function testZeroWithEmptyIdsIncludesProductOnlyInSecondView(): void
    {
        $this->runRegeneration(0, [1, 2], null, []);
    }

    public function testZeroWithNullIdsIncludesProductOnlyInSecondView(): void
    {
        $this->runRegeneration(0, [1, 2], null, null);
    }

    public function testNullWithEmptyIdsIncludesProductOnlyInSecondView(): void
    {
        $this->runRegeneration(null, [1, 2], null, []);
    }

    public function testNullWithNullIdsIncludesProductOnlyInSecondView(): void
    {
        $this->runRegeneration(null, [1, 2], null, null);
    }

    /**
     * @param int|null $storeId
     * @param int[] $expectedIds
     * @param array<string, mixed>|null $params
     * @param int[]|null $productIds
     */
    private function runRegeneration(
        ?int $storeId,
        array $expectedIds,
        ?array $params = null,
        ?array $productIds = [1001]
    ): void {
        $stores = [];
        foreach ([0, 1, 2] as $id) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $store->method('getName')->willReturn('View ' . $id);
            $stores[$id] = $store;
        }
        $manager = $this->createMock(StoreManagerInterface::class);
        if ($storeId === null || $storeId === 0) {
            $manager->expects(self::never())->method('getStore');
            $manager->expects(self::once())->method('getStores')->with(false)->willReturn([
                1 => $stores[1],
                2 => $stores[2]
            ]);
        } else {
            $manager->expects(self::once())->method('getStore')->with($storeId)->willReturn($stores[$storeId]);
            $manager->expects(self::never())->method('getStores');
        }

        $collections = [];
        $expectedProducts = [];
        $expectedRewrites = [];
        $expectedProductIds = [];
        foreach ($expectedIds as $id) {
            $productId = empty($productIds) ? 1000 + $id : 1001;
            $expectedProductIds[] = $productId;
            $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
                ->onlyMethods(['getId'])->getMock();
            $product->expects(self::atLeastOnce())->method('getId')->willReturn($productId);
            $product->setUrlKey('localized-key-' . $id);
            $expectedProducts[] = $product;
            $rewrite = new UrlRewrite([], new Json());
            $rewrite->setEntityId($productId)->setStoreId($id)->setRequestPath('localized-key-' . $id . '.html');
            $expectedRewrites[] = $rewrite;
            $collection = $this->createMock(Collection::class);
            $collection->expects(self::once())->method('setStoreId')->with($id)->willReturnSelf();
            $collection->expects(self::once())->method('addStoreFilter')->with($id)->willReturnSelf();
            $collection->method('addAttributeToSelect')->willReturnSelf();
            $collection->method('addFieldToFilter')->willReturnSelf();
            $collection->expects(empty($productIds) ? self::once() : self::never())
                ->method('getAllIds')->willReturn([$productId]);
            $collection->expects(self::once())->method('addIdFilter')->with([$productId])->willReturnSelf();
            $collection->method('getIterator')->willReturnCallback(static function () use ($product) {
                return new ArrayIterator([$product]);
            });
            $collections[] = $collection;
        }

        $generator = $this->createMock(ProductUrlRewriteGenerator::class);
        $generatedIds = [];
        $generator->expects(self::exactly(count($expectedIds)))->method('generate')->willReturnCallback(
            function (Product $product) use (&$generatedIds, $expectedIds, $expectedProducts, $expectedRewrites) {
                $index = count($generatedIds);
                self::assertSame($expectedProducts[$index], $product);
                self::assertSame($expectedIds[$index], $product->getStoreId());
                self::assertSame('localized-key-' . $expectedIds[$index], $product->getUrlKey());
                $generatedIds[] = $product->getStoreId();
                return [$expectedRewrites[$index]];
            }
        );
        $persist = $this->createMock(UrlPersistInterface::class);
        $deletedIds = [];
        $persist->expects(self::exactly(count($expectedIds)))->method('deleteByData')->willReturnCallback(
            function (array $data) use (&$deletedIds, $expectedProductIds) {
                self::assertSame([$expectedProductIds[count($deletedIds)]], $data[UrlRewrite::ENTITY_ID]);
                self::assertSame(ProductUrlRewriteGenerator::ENTITY_TYPE, $data[UrlRewrite::ENTITY_TYPE]);
                self::assertSame(0, $data[UrlRewrite::REDIRECT_TYPE]);
                $deletedIds[] = $data[UrlRewrite::STORE_ID];
            }
        );
        $persistedIds = [];
        $persist->expects(self::exactly(count($expectedIds)))->method('replace')->willReturnCallback(
            function (array $urls) use (&$persistedIds, $expectedRewrites) {
                self::assertSame([$expectedRewrites[count($persistedIds)]], $urls);
                $persistedIds[] = $urls[0]->getStoreId();
                return $urls;
            }
        );
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::exactly(count($expectedIds)))->method('create')->willReturnOnConsecutiveCalls(
            ...$collections
        );
        $service = new RegenerateProductUrl($factory, $generator, $persist, $manager);
        if ($params === null) {
            $service->execute($productIds, $storeId);
        } else {
            $this->executeGridAction($service, $params);
        }
        self::assertSame($expectedIds, $generatedIds);
        self::assertSame($expectedIds, $deletedIds);
        self::assertSame($expectedIds, $persistedIds);
        self::assertSame(count($expectedIds), $service->getRegeneratedCount());
    }

    /**
     * @param RegenerateProductUrl $service
     * @param array<string, mixed> $params
     */
    private function executeGridAction(RegenerateProductUrl $service, array $params): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static function ($key, $default = null) use ($params) {
            return $params[$key] ?? $default;
        });
        $selected = $this->createStub(Collection::class);
        $selected->method('getAllIds')->willReturn([1001]);
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($selected);
        $filter = $this->createMock(Filter::class);
        $filter->expects(self::once())->method('getCollection')->with($selected)->willReturn($selected);
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('catalog/product/index')->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addSuccessMessage');
        $messages->expects(self::never())->method('addExceptionMessage');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getResultRedirectFactory')->willReturn($redirectFactory);
        $action = new ProductAction($factory, $filter, $service, $context);
        self::assertSame($redirect, $action->execute());
    }
}
