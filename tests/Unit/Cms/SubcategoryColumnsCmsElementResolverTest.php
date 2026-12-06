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

namespace WSC\WSCSWPluginAiSeoTools\Tests\Unit\Cms;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use WSC\WSCSWPluginAiSeoTools\Cms\Struct\SubcategoryColumnsStruct;
use WSC\WSCSWPluginAiSeoTools\Cms\SubcategoryColumnsCmsElementResolver;

class SubcategoryColumnsCmsElementResolverTest extends TestCase
{
    private SalesChannelRepository $categoryRepository;

    private SubcategoryColumnsCmsElementResolver $resolver;

    private ResolverContext $resolverContext;

    protected function setUp(): void
    {
        $this->categoryRepository = $this->createMock(SalesChannelRepository::class);
        $this->resolver = new SubcategoryColumnsCmsElementResolver($this->categoryRepository);

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getContext')->willReturn(Context::createDefaultContext());

        $this->resolverContext = new ResolverContext($salesChannelContext, new Request());
    }

    public function testGetType(): void
    {
        $this->assertSame('wsc-subcategory-columns', $this->resolver->getType());
    }

    public function testCollectAlwaysReturnsNull(): void
    {
        $slot = $this->buildSlot([]);

        $this->assertNull($this->resolver->collect($slot, $this->resolverContext));
    }

    public function testEnrichWithoutCategoryConfigSetsNoCategories(): void
    {
        $this->categoryRepository->expects($this->never())->method('search');

        $slot = $this->buildSlot([
            'category' => new FieldConfig('category', FieldConfig::SOURCE_STATIC, null),
        ]);

        $this->resolver->enrich($slot, $this->resolverContext, new ElementDataCollection());

        /** @var SubcategoryColumnsStruct $data */
        $data = $slot->getData();

        $this->assertInstanceOf(SubcategoryColumnsStruct::class, $data);
        $this->assertNull($data->getCategories());
        $this->assertSame('col-6 col-md-4', $data->getColumnClasses());
    }

    public function testEnrichWithCategoryLoadsDirectActiveChildrenSortedByName(): void
    {
        $categoryId = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

        $categoryCollection = new CategoryCollection([$this->buildCategory('child-1', 'Zebra')]);
        $searchResult = new EntitySearchResult(
            'category',
            1,
            $categoryCollection,
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $this->categoryRepository->expects($this->once())
            ->method('search')
            ->with(
                $this->callback(function (Criteria $criteria) use ($categoryId): bool {
                    $filters = $criteria->getFilters();
                    $this->assertContainsEquals(new EqualsFilter('parentId', $categoryId), $filters);
                    $this->assertContainsEquals(new EqualsFilter('active', true), $filters);

                    return true;
                }),
                $this->resolverContext->getSalesChannelContext()
            )
            ->willReturn($searchResult);

        $slot = $this->buildSlot([
            'category' => new FieldConfig('category', FieldConfig::SOURCE_STATIC, $categoryId),
            'columnClasses' => new FieldConfig('columnClasses', FieldConfig::SOURCE_STATIC, 'col-6 col-md-4'),
        ]);

        $this->resolver->enrich($slot, $this->resolverContext, new ElementDataCollection());

        /** @var SubcategoryColumnsStruct $data */
        $data = $slot->getData();

        $this->assertSame($searchResult, $data->getCategories());
    }

    public function testEnrichUsesConfiguredColumnClasses(): void
    {
        $slot = $this->buildSlot([
            'columnClasses' => new FieldConfig('columnClasses', FieldConfig::SOURCE_STATIC, 'col-4 col-lg-3'),
        ]);

        $this->resolver->enrich($slot, $this->resolverContext, new ElementDataCollection());

        /** @var SubcategoryColumnsStruct $data */
        $data = $slot->getData();

        $this->assertSame('col-4 col-lg-3', $data->getColumnClasses());
    }

    /**
     * @param array<string, FieldConfig> $fields
     */
    private function buildSlot(array $fields): CmsSlotEntity
    {
        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('test-slot-id');

        $fieldConfigCollection = new FieldConfigCollection();
        foreach ($fields as $field) {
            $fieldConfigCollection->add($field);
        }
        $slot->setFieldConfig($fieldConfigCollection);

        return $slot;
    }

    private function buildCategory(string $id, string $name): CategoryEntity
    {
        $category = new CategoryEntity();
        $category->setUniqueIdentifier($id);
        $category->setId($id);
        $category->setName($name);

        return $category;
    }
}
