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

use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;
use WSC\WSCSWPluginAiSeoTools\Service\DebugLogger;

/**
 * Subscriber für ProductPageLoadedEvent.
 * Verarbeitet Modul 2 (Canonical URL) und Modul 3 (Robots-Meta-Tag).
 * Läuft mit niedriger Priorität (-100) als letzter Subscriber.
 */
class ProductPageSubscriber implements EventSubscriberInterface
{
    /**
     * Shopware-Core-Config-Key für den globalen Robots-Meta-Tag (Ebene 1).
     * Einstellbar im Admin unter: Einstellungen → Allgemein → Meta Robots
     * ACHTUNG: Dieser Key darf NIEMALS geändert werden.
     */
    private const GLOBAL_ROBOTS_CONFIG_KEY = 'core.basicInformation.metaRobots';

    /**
     * @param EntityRepository<EntityCollection<Entity>> $productRepository
     */
    public function __construct(
        private readonly EntityRepository $productRepository,
        private readonly RouterInterface $router,
        private readonly SystemConfigService $systemConfigService,
        private readonly DebugLogger $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductPageLoadedEvent::class => ['onProductPageLoaded', -100],
        ];
    }

    public function onProductPageLoaded(ProductPageLoadedEvent $event): void
    {
        $product = $event->getPage()->getProduct();
        $salesChannelId = $event->getSalesChannelContext()->getSalesChannelId();

        $this->logger->debug(
            'ProductPageLoaded: id=' . $product->getId()
            . ', name=' . $product->getName()
            . ', isVariant=' . ($product->getParentId() !== null ? 'YES' : 'NO'),
            $salesChannelId
        );

        // Hauptartikel einmal laden und für beide Module weitergeben (spart DB-Abfrage)
        $parent = null;
        if ($product->getParentId() !== null) {
            $parent = $this->loadParentWithLanguageFallback(
                $product->getParentId(),
                $event->getSalesChannelContext()
            );

            if ($parent === null) {
                $this->logger->error(
                    'Hauptartikel konnte nicht geladen werden. parentId=' . $product->getParentId(),
                    salesChannelId: $salesChannelId
                );
            }
        }

        // Modul 2: Canonical URL
        $this->handleCanonical($event, $product, $parent, $salesChannelId);

        // Modul 3: Robots-Meta-Tag
        $this->handleRobots($event, $product, $parent, $salesChannelId);
    }

    // -------------------------------------------------------------------------
    // Modul 2: Canonical URL für Produktvarianten
    // -------------------------------------------------------------------------

    private function handleCanonical(
        ProductPageLoadedEvent $event,
        SalesChannelProductEntity $product,
        ?ProductEntity $parent,
        string $salesChannelId
    ): void {
        // Nur für Varianten relevant
        if ($product->getParentId() === null) {
            $this->logger->debug('Canonical: kein Elternartikel → übersprungen', $salesChannelId);
            return;
        }

        if ($parent === null) {
            return;
        }

        // Priorität 1: Eigene Canonical-URL (überschreibt alles)
        $customUrl = $this->getCustomUrl($parent, $salesChannelId);
        if ($customUrl !== null) {
            $this->logger->debug('Canonical: eigene URL wird verwendet: ' . $customUrl, $salesChannelId);
            $this->applyCanonical($event, $customUrl);
            return;
        }

        // Priorität 2: Canonical-Verhalten aus Custom Field (Switch)
        $active = $this->getCanonicalActive($parent);
        $this->logger->debug('Canonical: active=' . ($active === null ? 'null' : ($active ? 'true' : 'false')), $salesChannelId);

        if ($active !== true) {
            // Aus/nicht gesetzt → kein Override, Shopware-Standard greift
            $this->logger->debug('Canonical: nicht aktiv → übersprungen', $salesChannelId);
            return;
        }

        $canonicalUrl = $this->generateParentUrl($parent, $event->getRequest(), $event->getSalesChannelContext());

        if ($canonicalUrl === null) {
            $this->logger->error(
                'Canonical: URL-Generierung fehlgeschlagen. parentId=' . $parent->getId(),
                salesChannelId: $salesChannelId
            );
            return;
        }

        $this->logger->debug('Canonical: generierte URL=' . $canonicalUrl, $salesChannelId);
        $this->applyCanonical($event, $canonicalUrl);
    }

    // -------------------------------------------------------------------------
    // Modul 3: Robots-Meta-Tag (3-Ebenen-Vererbung)
    // -------------------------------------------------------------------------

    private function handleRobots(
        ProductPageLoadedEvent $event,
        SalesChannelProductEntity $product,
        ?ProductEntity $parent,
        string $salesChannelId
    ): void {
        // Ebene 3: Variante (nur wenn aktuelles Produkt eine Variante ist)
        if ($product->getParentId() !== null) {
            $variantRobots = $this->getFieldValue($product, CustomFieldsInstaller::FIELD_ROBOTS_TAG);
            $this->logger->debug('Robots Ebene 3 (Variante): ' . ($variantRobots ?? 'null'), $salesChannelId);

            if ($variantRobots !== null && $variantRobots !== 'inherit') {
                $this->logger->debug('Robots: Variante setzt Wert → ' . $variantRobots, $salesChannelId);
                $this->applyRobots($event, $variantRobots, $salesChannelId);
                return;
            }

            $this->logger->debug('Robots: Variante erbt → prüfe Hauptartikel', $salesChannelId);
        }

        // Ebene 2: Hauptartikel
        // Bei Variante: parent aus Phase-oben; bei Hauptartikel: product selbst
        $mainProduct = $parent ?? $product;
        $mainRobots = $this->getFieldValue($mainProduct, CustomFieldsInstaller::FIELD_ROBOTS_TAG);
        $this->logger->debug('Robots Ebene 2 (Hauptartikel): ' . ($mainRobots ?? 'null'), $salesChannelId);

        if ($mainRobots !== null && $mainRobots !== 'inherit') {
            $this->logger->debug('Robots: Hauptartikel setzt Wert → ' . $mainRobots, $salesChannelId);
            $this->applyRobots($event, $mainRobots, $salesChannelId);
            return;
        }

        $this->logger->debug('Robots: Hauptartikel erbt → prüfe Shopware-Global', $salesChannelId);

        // Ebene 1: Shopware-Globaleinstellung
        $globalRobots = $this->systemConfigService->getString(
            self::GLOBAL_ROBOTS_CONFIG_KEY,
            $salesChannelId
        );

        if (trim($globalRobots) !== '') {
            $this->logger->debug('Robots: Shopware-Global setzt Wert → ' . $globalRobots, $salesChannelId);
            $this->applyRobots($event, $globalRobots, $salesChannelId);
            return;
        }

        // Fallback: kein Wert → kein eigenes Tag → Shopware-Standard greift
        $this->logger->debug('Robots: kein Wert auf keiner Ebene → Shopware-Standard greift', $salesChannelId);
    }

    // -------------------------------------------------------------------------
    // Hilfsmethoden
    // -------------------------------------------------------------------------

    /**
     * Lädt den Hauptartikel mit intelligentem Sprachfallback für Canonical.
     *
     * Logik:
     * 1. Hauptartikel in aktueller Sprache laden (Sprachen mit nativer Shopware-Kette,
     *    z. B. Österreich/Schweiz als Kind von Deutsch, bekommen den Wert hier bereits
     *    automatisch über Shopwares eigene Feld-Vererbung aufgelöst).
     * 2. Wenn FIELD_CANONICAL_BEHAVIOR gesetzt (true/false) → direkt verwenden.
     * 3. Wenn nicht gesetzt (z. B. unabhängige Sprache ohne Kette, wie "English") →
     *    Fallback zur Standard-Sprache.
     */
    private function loadParentWithLanguageFallback(
        string $parentId,
        SalesChannelContext $context
    ): ?ProductEntity {
        $criteria = new Criteria([$parentId]);
        $criteria->addAssociation('seoUrls');

        $currentContext = $context->getContext();
        $currentLanguageId = $currentContext->getLanguageId();

        // Schritt 1: Laden in aktueller Sprache
        $parentCurrentLang = null;
        $currentContext->scope(
            Context::SYSTEM_SCOPE,
            function (Context $scopedContext) use ($criteria, $parentId, &$parentCurrentLang): void {
                $parentCurrentLang = $this->productRepository->search($criteria, $scopedContext)->get($parentId);
            }
        );

        if ($parentCurrentLang === null) {
            return null;
        }

        // Schritt 2: Wenn Canonical-Feld explizit gesetzt → direkt verwenden
        $fieldValue = $this->getCanonicalActive($parentCurrentLang);
        if ($fieldValue !== null) {
            return $parentCurrentLang;
        }

        // Schritt 3: nicht gesetzt → Fallback zur Standard-Sprache
        if ($currentLanguageId === Defaults::LANGUAGE_SYSTEM) {
            return $parentCurrentLang;
        }

        $defaultContext = new Context(
            $currentContext->getSource(),
            $currentContext->getRuleIds(),
            $currentContext->getCurrencyId(),
            [Defaults::LANGUAGE_SYSTEM],
            $currentContext->getVersionId(),
            $currentContext->getCurrencyFactor(),
            $currentContext->considerInheritance(),
            $currentContext->getTaxState(),
            $currentContext->getRounding()
        );

        $parentDefaultLang = null;
        $defaultContext->scope(
            Context::SYSTEM_SCOPE,
            function (Context $scopedContext) use ($criteria, $parentId, &$parentDefaultLang): void {
                $parentDefaultLang = $this->productRepository->search($criteria, $scopedContext)->get($parentId);
            }
        );

        return $parentDefaultLang ?? $parentCurrentLang;
    }

    private function getCustomUrl(ProductEntity $parent, string $salesChannelId): ?string
    {
        $url = $this->getFieldValue($parent, CustomFieldsInstaller::FIELD_CANONICAL_CUSTOM_URL);

        if (is_string($url) && trim($url) !== '') {
            return trim($url);
        }

        return null;
    }

    private function applyCanonical(ProductPageLoadedEvent $event, string $canonicalUrl): void
    {
        $metaInformation = $event->getPage()->getMetaInformation();

        if ($metaInformation === null) {
            $this->logger->error(
                'Canonical: MetaInformation ist null, Tag kann nicht gesetzt werden.',
                salesChannelId: $event->getSalesChannelContext()->getSalesChannelId()
            );
            return;
        }

        $metaInformation->setCanonical($canonicalUrl);
        $this->logger->debug(
            'Canonical: Tag gesetzt: ' . $canonicalUrl,
            $event->getSalesChannelContext()->getSalesChannelId()
        );
    }

    private function applyRobots(ProductPageLoadedEvent $event, string $robotsValue, string $salesChannelId): void
    {
        $metaInformation = $event->getPage()->getMetaInformation();

        if ($metaInformation === null) {
            $this->logger->error(
                'Robots: MetaInformation ist null, Tag kann nicht gesetzt werden.',
                salesChannelId: $salesChannelId
            );
            return;
        }

        $metaInformation->setRobots($robotsValue);
        $this->logger->debug('Robots: Tag gesetzt: ' . $robotsValue, $salesChannelId);
    }

    private function generateParentUrl(
        ProductEntity $parent,
        Request $request,
        SalesChannelContext $context
    ): ?string {
        try {
            $seoUrls = $parent->getSeoUrls();

            if ($seoUrls !== null && $seoUrls->count() > 0) {
                foreach ($seoUrls as $seoUrl) {
                    if ($seoUrl->getIsCanonical()
                        && $seoUrl->getSalesChannelId() === $context->getSalesChannel()->getId()
                    ) {
                        return $request->getSchemeAndHttpHost() . '/' . $seoUrl->getSeoPathInfo();
                    }
                }
            }

            return $this->router->generate(
                'frontend.detail.page',
                ['productId' => $parent->getId()],
                UrlGeneratorInterface::ABSOLUTE_URL
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Canonical: URL-Generierung fehlgeschlagen',
                $e,
                $context->getSalesChannelId()
            );
            return null;
        }
    }

    /**
     * Liest einen Custom-Field-Wert aus einem Produkt aus.
     * Gibt null zurück wenn Custom Fields nicht vorhanden oder Feld nicht gesetzt.
     */
    private function getFieldValue(ProductEntity $product, string $fieldKey): ?string
    {
        $customFields = $product->getCustomFields();

        if ($customFields === null) {
            return null;
        }

        $value = $customFields[$fieldKey] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Liest den Canonical-Switch (FIELD_CANONICAL_BEHAVIOR) aus einem Produkt aus.
     * Gibt null zurück wenn nicht gesetzt (weder true noch false gespeichert).
     */
    private function getCanonicalActive(ProductEntity $product): ?bool
    {
        $customFields = $product->getCustomFields();

        if ($customFields === null) {
            return null;
        }

        $value = $customFields[CustomFieldsInstaller::FIELD_CANONICAL_BEHAVIOR] ?? null;

        return is_bool($value) ? $value : null;
    }
}
