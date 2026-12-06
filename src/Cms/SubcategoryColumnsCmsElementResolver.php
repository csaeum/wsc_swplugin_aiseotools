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

namespace WSC\WSCSWPluginAiSeoTools\Cms;

use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\CriteriaCollection;
use Shopware\Core\Content\Cms\DataResolver\Element\AbstractCmsElementResolver;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use WSC\WSCSWPluginAiSeoTools\Cms\Struct\SubcategoryColumnsStruct;

/**
 * CMS-Element-Resolver für den "Unterkategorien-Spalten"-Baustein (Issue #19):
 * lädt die direkten, aktiven Unterkategorien der im Block konfigurierten Kategorie.
 *
 * ACHTUNG: Lädt bewusst NICHT über collect()/CriteriaCollection (CategoryDefinition),
 * sondern direkt über das injizierte sales_channel.category.repository in enrich().
 * Grund: CmsSlotsDataResolver besitzt nur für "product" eine registrierte
 * Sales-Channel-Repository-Zuordnung (siehe Shopware\Core\Content\DependencyInjection\cms.xml).
 * Für "category" fällt CriteriaCollection deshalb auf das normale, NICHT
 * Sales-Channel-fähige category.repository zurück – das feuert
 * "sales_channel.category.loaded" nicht, wodurch category.seoUrl leer bliebe
 * (per Live-Test in DDEV verifiziert: href blieb leer). Der direkte Weg über
 * sales_channel.category.repository umgeht das und liefert echte seoUrl-Werte.
 *
 * Sortierung erfolgt nach Name, NICHT nach der manuellen Admin-Baumreihenfolge
 * (afterCategoryId-Kette) – das würde eine eigene Baum-Auflösung erfordern.
 */
class SubcategoryColumnsCmsElementResolver extends AbstractCmsElementResolver
{
    /**
     * @param SalesChannelRepository<EntityCollection<Entity>> $categoryRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $categoryRepository,
    ) {
    }

    public function getType(): string
    {
        return 'wsc-subcategory-columns';
    }

    public function collect(CmsSlotEntity $slot, ResolverContext $resolverContext): ?CriteriaCollection
    {
        return null;
    }

    public function enrich(CmsSlotEntity $slot, ResolverContext $resolverContext, ElementDataCollection $result): void
    {
        $struct = new SubcategoryColumnsStruct();
        $slot->setData($struct);

        $config = $slot->getFieldConfig();

        $columnClassesConfig = $config->get('columnClasses');
        if ($columnClassesConfig !== null && $columnClassesConfig->getValue()) {
            $struct->setColumnClasses($columnClassesConfig->getStringValue());
        }

        $categoryConfig = $config->get('category');
        if ($categoryConfig === null || !$categoryConfig->getValue()) {
            return;
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('parentId', $categoryConfig->getStringValue()));
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addSorting(new FieldSorting('name'));

        $categories = $this->categoryRepository->search($criteria, $resolverContext->getSalesChannelContext());

        $struct->setCategories($categories);
    }
}
