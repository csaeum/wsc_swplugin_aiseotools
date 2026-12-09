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

namespace WSC\WSCSWPluginAiSeoTools\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Shopware\Core\Content\Sitemap\Event\SitemapQueryEvent;
use Shopware\Core\Content\Sitemap\Provider\ProductUrlProvider;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;

/**
 * Modul 4: Sitemap-Optimierung für Produktvarianten.
 *
 * Schließt Varianten-URLs aus der Sitemap aus, wenn der Hauptartikel
 * "Canonical auf Hauptartikel setzen" (active) oder eine eigene Canonical-URL
 * konfiguriert hat. In diesen Fällen ist die Hauptartikel-URL die maßgebliche
 * URL und Varianten-URLs würden als Duplikate gewertet.
 *
 * Nicht betroffen:
 * - Varianten deren Hauptartikel auf Standard-Shopware (inherit/leer) steht
 * - Varianten deren Hauptartikel "Inaktiv" gesetzt hat
 * - Standalone-Produkte (kein Elternartikel)
 *
 * Technische Anmerkung:
 * custom_fields liegen in product_translation, nicht in product.
 * Geprüft wird per NOT EXISTS Subquery ob irgendeine Sprachvariante
 * des Hauptartikels canonical = active oder eine Custom-URL gesetzt hat.
 */
class SitemapSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            SitemapQueryEvent::class => 'onSitemapQuery',
        ];
    }

    public function onSitemapQuery(SitemapQueryEvent $event): void
    {
        // Nur den Produkt-Query anpassen, andere Sitemap-Queries unberührt lassen
        if ($event->getName() !== ProductUrlProvider::QUERY_EVENT_NAME) {
            return;
        }

        $query = $event->query;

        // Variante ausschließen wenn der Hauptartikel Canonical = active
        // ODER eine eigene Canonical-URL gesetzt hat.
        //
        // Hinweis: custom_fields sind nicht in der product-Tabelle, sondern in
        // product_translation gespeichert. Daher Subquery auf product_translation.
        //
        // JSON null wird von JSON_UNQUOTE zum Text "null" und würde als gesetzte
        // Custom-URL zählen, daher NULLIF(…, 'null') (Issue #5).
        //
        // NOT EXISTS prüft ob es eine Übersetzung des Hauptartikels gibt, die
        // canonical = active ODER eine Custom-URL gesetzt hat.
        $query->andWhere(
            '(`product`.parent_id IS NULL OR NOT EXISTS (
                SELECT 1 FROM product_translation AS wsc_pt
                WHERE wsc_pt.product_id = `product`.parent_id
                AND wsc_pt.product_version_id = :wscLiveVersionId
                AND (
                    IFNULL(JSON_UNQUOTE(JSON_EXTRACT(wsc_pt.custom_fields, :wscCanonicalBehaviorKey)), \'\') IN (:wscCanonicalActiveValues)
                    OR IFNULL(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(wsc_pt.custom_fields, :wscCanonicalCustomUrlKey)), \'null\'), \'\') != \'\'
                )
            ))'
        );

        $query->setParameter('wscLiveVersionId', Uuid::fromHexToBytes(Defaults::LIVE_VERSION));
        $query->setParameter('wscCanonicalBehaviorKey', '$.wsc_ai_seo_canonical_behavior');
        $query->setParameter('wscCanonicalActiveValues', CustomFieldsInstaller::CANONICAL_BEHAVIOR_ACTIVE_VALUES, ArrayParameterType::STRING);
        $query->setParameter('wscCanonicalCustomUrlKey', '$.wsc_ai_seo_canonical_custom_url');
    }
}
