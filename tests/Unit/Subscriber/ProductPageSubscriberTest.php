<?php

declare(strict_types=1);

/*
 * This file is part of wsc_swplugin_aiseotools.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

namespace WSC\WSCSWPluginAiSeoTools\Tests\Unit\Subscriber;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Page\MetaInformation;
use Shopware\Storefront\Page\Product\ProductPage;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;
use WSC\WSCSWPluginAiSeoTools\Service\DebugLogger;
use WSC\WSCSWPluginAiSeoTools\Subscriber\ProductPageSubscriber;

class ProductPageSubscriberTest extends TestCase
{
    private EntityRepository $productRepository;
    private RouterInterface $router;
    private SystemConfigService $systemConfigService;
    private DebugLogger $logger;
    private ProductPageSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->productRepository   = $this->createMock(EntityRepository::class);
        $this->router              = $this->createMock(RouterInterface::class);
        $this->systemConfigService = $this->createMock(SystemConfigService::class);
        $this->logger              = $this->createMock(DebugLogger::class);

        $this->subscriber = new ProductPageSubscriber(
            $this->productRepository,
            $this->router,
            $this->systemConfigService,
            $this->logger
        );
    }

    public function testGetSubscribedEventsRegistersProductPageLoadedEvent(): void
    {
        $events = ProductPageSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(ProductPageLoadedEvent::class, $events);
    }

    // -------------------------------------------------------------------------
    // Canonical URL Tests (Modul 2)
    // -------------------------------------------------------------------------

    public function testCanonicalNotSetForMainProduct(): void
    {
        // Hauptartikel (kein parentId) → kein Canonical
        $product = $this->createProduct(null, []);
        $metaInfo = $this->createMetaInformation();
        $event = $this->createEvent($product, $metaInfo);

        $metaInfo->expects($this->never())->method('setCanonical');

        $this->subscriber->onProductPageLoaded($event);
    }

    public function testCanonicalSetToParentUrlWhenActive(): void
    {
        $parentId = 'parent-id-123';
        $product  = $this->createProduct($parentId, []);
        $parent   = $this->createParentProduct($parentId, [
            CustomFieldsInstaller::FIELD_CANONICAL_BEHAVIOR => true,
        ]);

        $this->mockProductRepository($parentId, $parent);
        $this->router->method('generate')->willReturn('https://example.com/main-product');

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->once())
            ->method('setCanonical')
            ->with($this->stringContains('main-product'));

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    public function testCanonicalNotSetWhenInactive(): void
    {
        $parentId = 'parent-id-123';
        $product  = $this->createProduct($parentId, []);
        $parent   = $this->createParentProduct($parentId, [
            CustomFieldsInstaller::FIELD_CANONICAL_BEHAVIOR => false,
        ]);

        $this->mockProductRepository($parentId, $parent);

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->never())->method('setCanonical');

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    public function testCanonicalUsesCustomUrlWithHighestPriority(): void
    {
        $parentId  = 'parent-id-123';
        $customUrl = 'https://example.com/my-custom-url';
        $product   = $this->createProduct($parentId, []);
        $parent    = $this->createParentProduct($parentId, [
            CustomFieldsInstaller::FIELD_CANONICAL_BEHAVIOR   => false,
            CustomFieldsInstaller::FIELD_CANONICAL_CUSTOM_URL => $customUrl,
        ]);

        $this->mockProductRepository($parentId, $parent);

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->once())
            ->method('setCanonical')
            ->with($customUrl);

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    public function testCanonicalNotSetWhenBehaviorNotConfigured(): void
    {
        $parentId = 'parent-id-123';
        $product  = $this->createProduct($parentId, []);
        $parent   = $this->createParentProduct($parentId, []);

        $this->mockProductRepository($parentId, $parent);

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->never())->method('setCanonical');

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    // -------------------------------------------------------------------------
    // Robots-Meta-Tag Tests (Modul 3)
    // -------------------------------------------------------------------------

    public function testRobotsSetFromVariantDirectly(): void
    {
        $parentId = 'parent-id-123';
        $product  = $this->createProduct($parentId, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'noindex,follow',
        ]);
        $parent = $this->createParentProduct($parentId, []);

        $this->mockProductRepository($parentId, $parent);

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->once())
            ->method('setRobots')
            ->with('noindex,follow');

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    public function testRobotsInheritedFromMainProductWhenVariantInherits(): void
    {
        $parentId = 'parent-id-123';
        $product  = $this->createProduct($parentId, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'inherit',
        ]);
        $parent = $this->createParentProduct($parentId, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'index,follow',
        ]);

        $this->mockProductRepository($parentId, $parent);

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->once())
            ->method('setRobots')
            ->with('index,follow');

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    public function testRobotsInheritedFromGlobalWhenBothInherit(): void
    {
        $parentId = 'parent-id-123';
        $product  = $this->createProduct($parentId, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'inherit',
        ]);
        $parent = $this->createParentProduct($parentId, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'inherit',
        ]);

        $this->mockProductRepository($parentId, $parent);

        $this->systemConfigService
            ->method('getString')
            ->with('core.basicInformation.metaRobots', $this->anything())
            ->willReturn('noindex,nofollow');

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->once())
            ->method('setRobots')
            ->with('noindex,nofollow');

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    public function testRobotsNotSetWhenAllLevelsInheritAndNoGlobal(): void
    {
        $parentId = 'parent-id-123';
        $product  = $this->createProduct($parentId, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'inherit',
        ]);
        $parent = $this->createParentProduct($parentId, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'inherit',
        ]);

        $this->mockProductRepository($parentId, $parent);

        $this->systemConfigService
            ->method('getString')
            ->willReturn('');

        $metaInfo = $this->createMetaInformation();
        // setRobots darf nicht aufgerufen werden → Shopware-Standard greift
        $metaInfo->expects($this->never())->method('setRobots');

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    public function testRobotsSetFromMainProductDirectly(): void
    {
        // Hauptartikel (kein Parent) mit eigenem Robots-Tag
        $product = $this->createProduct(null, [
            CustomFieldsInstaller::FIELD_ROBOTS_TAG => 'noindex,nofollow',
        ]);

        $metaInfo = $this->createMetaInformation();
        $metaInfo->expects($this->once())
            ->method('setRobots')
            ->with('noindex,nofollow');

        $event = $this->createEvent($product, $metaInfo);
        $this->subscriber->onProductPageLoaded($event);
    }

    // -------------------------------------------------------------------------
    // Hilfsmethoden für Test-Setup
    // -------------------------------------------------------------------------

    private function createProduct(?string $parentId, array $customFields): SalesChannelProductEntity
    {
        $product = $this->createMock(SalesChannelProductEntity::class);
        $product->method('getId')->willReturn('product-id-' . uniqid());
        $product->method('getName')->willReturn('Test Produkt');
        $product->method('getParentId')->willReturn($parentId);
        $product->method('getCustomFields')->willReturn($customFields ?: null);
        return $product;
    }

    private function createParentProduct(string $id, array $customFields): ProductEntity
    {
        $parent = $this->createMock(ProductEntity::class);
        $parent->method('getId')->willReturn($id);
        $parent->method('getCustomFields')->willReturn($customFields ?: null);
        $parent->method('getSeoUrls')->willReturn(null);
        return $parent;
    }

    private function mockProductRepository(string $parentId, ProductEntity $parent): void
    {
        $collection   = new EntityCollection([$parentId => $parent]);
        $searchResult = $this->createMock(EntitySearchResult::class);
        $searchResult->method('get')->with($parentId)->willReturn($parent);

        $this->productRepository
            ->method('search')
            ->willReturn($searchResult);
    }

    private function createMetaInformation(): MetaInformation&\PHPUnit\Framework\MockObject\MockObject
    {
        return $this->createMock(MetaInformation::class);
    }

    private function createEvent(SalesChannelProductEntity $product, MetaInformation $metaInfo): ProductPageLoadedEvent
    {
        $page = $this->createMock(ProductPage::class);
        $page->method('getProduct')->willReturn($product);
        $page->method('getMetaInformation')->willReturn($metaInfo);

        $salesChannel = $this->createMock(SalesChannelEntity::class);
        $salesChannel->method('getId')->willReturn('sales-channel-id-123');

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn('sales-channel-id-123');
        $salesChannelContext->method('getContext')->willReturn(Context::createDefaultContext());
        $salesChannelContext->method('getSalesChannel')->willReturn($salesChannel);

        $event = $this->createMock(ProductPageLoadedEvent::class);
        $event->method('getPage')->willReturn($page);
        $event->method('getSalesChannelContext')->willReturn($salesChannelContext);
        $event->method('getRequest')->willReturn(new Request());

        return $event;
    }
}
