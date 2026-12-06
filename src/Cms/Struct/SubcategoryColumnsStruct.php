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

namespace WSC\WSCSWPluginAiSeoTools\Cms\Struct;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Struct\Struct;

/**
 * Datenträger für den "Unterkategorien-Spalten"-CMS-Baustein: die direkten,
 * aktiven Unterkategorien der im Block ausgewählten Kategorie sowie die im
 * Konfigurationspanel hinterlegten Bootstrap-Spaltenklassen (z. B. "col-6 col-md-4").
 */
class SubcategoryColumnsStruct extends Struct
{
    /** @var EntityCollection<Entity>|null */
    protected ?EntityCollection $categories = null;

    protected string $columnClasses = 'col-6 col-md-4';

    /**
     * @return EntityCollection<Entity>|null
     */
    public function getCategories(): ?EntityCollection
    {
        return $this->categories;
    }

    /**
     * @param EntityCollection<Entity>|null $categories
     */
    public function setCategories(?EntityCollection $categories): void
    {
        $this->categories = $categories;
    }

    public function getColumnClasses(): string
    {
        return $this->columnClasses;
    }

    public function setColumnClasses(string $columnClasses): void
    {
        $this->columnClasses = $columnClasses;
    }

    public function getApiAlias(): string
    {
        return 'wsc_ai_seo_subcategory_columns_struct';
    }
}
