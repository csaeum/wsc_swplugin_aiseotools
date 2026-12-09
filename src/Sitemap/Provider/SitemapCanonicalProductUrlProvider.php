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

namespace WSC\WSCSWPluginAiSeoTools\Sitemap\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Sitemap\Provider\AbstractUrlProvider;
use Shopware\Core\Content\Sitemap\Struct\Url;
use Shopware\Core\Content\Sitemap\Struct\UrlResult;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\FetchModeHelper;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;

/**
 * Modul 4: Fügt Hauptartikel-URLs zur Sitemap hinzu wenn deren Canonical auf "aktiv" steht.
 *
 * Shopware schließt Hauptartikel mit Varianten standardmäßig aus der Sitemap aus
 * (child_count > 0). Wenn jedoch unser Plugin das Canonical aller Varianten auf den
 * Hauptartikel setzt, muss die Hauptartikel-URL explizit zur Sitemap hinzugefügt werden.
 *
 * Betroffen:
 * - Hauptartikel mit canonical_behavior = 'active' (alle Varianten zeigen auf Hauptartikel)
 * - Hauptartikel mit gesetzter Custom-Canonical-URL
 */
class SitemapCanonicalProductUrlProvider extends AbstractUrlProvider
{
    private const CHANGE_FREQ = 'hourly';
    private const ROUTE_NAME  = 'frontend.detail.page';

    public function __construct(
        private readonly Connection $connection,
        private readonly RouterInterface $router,
    ) {
    }

    public function getDecorated(): AbstractUrlProvider
    {
        throw new DecorationPatternException(self::class);
    }

    public function getName(): string
    {
        return 'wsc_canonical_product';
    }

    /**
     * @throws \Exception
     */
    public function getUrls(SalesChannelContext $context, int $limit, ?int $offset = null): UrlResult
    {
        $numericOffset = $offset ?? 0;

        $products = $this->getMainProductsWithActiveCanonical($context, $limit, $numericOffset);

        if ($products === []) {
            return new UrlResult([], null);
        }

        // SEO-URLs für alle gefundenen Hauptartikel laden (nutzt Helper aus AbstractUrlProvider)
        $hexIds = array_column($products, 'id');
        $seoUrls = $this->getSeoUrls($hexIds, self::ROUTE_NAME, $context, $this->connection);

        /** @var array<string, array{seo_path_info: string}> $seoUrls */
        $seoUrls = FetchModeHelper::groupUnique($seoUrls);

        $urls = [];
        $url  = new Url();

        foreach ($products as $product) {
            $lastMod = $product['updated_at'] ?: $product['created_at'];
            $lastMod = (new \DateTime($lastMod))->format(Defaults::STORAGE_DATE_TIME_FORMAT);

            $newUrl = clone $url;

            if (isset($seoUrls[$product['id']])) {
                $newUrl->setLoc($seoUrls[$product['id']]['seo_path_info']);
            } else {
                $newUrl->setLoc($this->router->generate(
                    self::ROUTE_NAME,
                    ['productId' => $product['id']],
                    UrlGeneratorInterface::ABSOLUTE_PATH
                ));
            }

            $newUrl->setLastmod(new \DateTime($lastMod));
            $newUrl->setChangefreq(self::CHANGE_FREQ);
            $newUrl->setResource(ProductEntity::class);
            $newUrl->setIdentifier($product['id']);

            $urls[] = $newUrl;
        }

        // Nächsten Offset berechnen: null wenn weniger Ergebnisse als limit → letzte Seite
        $nextOffset = count($products) === $limit ? $numericOffset + $limit : null;

        return new UrlResult($urls, $nextOffset);
    }

    /**
     * Lädt Hauptartikel mit aktivem Canonical oder gesetzter Custom-URL.
     * Nur aktive, sichtbare Produkte mit Varianten (child_count > 0).
     *
     * @return list<array{id: string, created_at: string, updated_at: string}>
     */
    private function getMainProductsWithActiveCanonical(
        SalesChannelContext $context,
        int $limit,
        int $offset
    ): array {
        $versionId     = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        $salesChannelId = Uuid::fromHexToBytes($context->getSalesChannelId());

        // JSON null wird von JSON_UNQUOTE zum Text "null" und würde als gesetzte
        // Custom-URL zählen, daher NULLIF(…, 'null') (Issue #5).
        /** @var list<array{id: string, created_at: string, updated_at: string}> $result */
        $result = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(p.id)) AS id, p.created_at, p.updated_at
             FROM product p
             INNER JOIN product_visibility pv
                 ON pv.product_id = p.id
                 AND pv.product_version_id = :versionId
                 AND pv.sales_channel_id = :salesChannelId
             WHERE p.version_id = :versionId
               AND p.parent_id IS NULL
               AND p.child_count > 0
               AND p.active = 1
               AND EXISTS (
                   SELECT 1 FROM product_translation pt
                   WHERE pt.product_id = p.id
                     AND pt.product_version_id = :versionId
                     AND (
                         IFNULL(JSON_UNQUOTE(JSON_EXTRACT(pt.custom_fields, :behaviorKey)), \'\') IN (:activeValues)
                         OR IFNULL(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(pt.custom_fields, :customUrlKey)), \'null\'), \'\') != \'\'
                     )
               )
             ORDER BY p.auto_increment
             LIMIT :limitVal OFFSET :offsetVal',
            [
                'versionId'    => $versionId,
                'salesChannelId' => $salesChannelId,
                'behaviorKey'  => '$.wsc_ai_seo_canonical_behavior',
                'activeValues' => CustomFieldsInstaller::CANONICAL_BEHAVIOR_ACTIVE_VALUES,
                'customUrlKey' => '$.wsc_ai_seo_canonical_custom_url',
                'limitVal'     => $limit,
                'offsetVal'    => $offset,
            ],
            [
                'activeValues' => ArrayParameterType::STRING,
                'limitVal'     => ParameterType::INTEGER,
                'offsetVal'    => ParameterType::INTEGER,
            ]
        );

        return $result;
    }
}
