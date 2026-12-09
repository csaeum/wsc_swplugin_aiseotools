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

namespace WSC\WSCSWPluginAiSeoTools\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Baut imagor-URLs für Medien — die einzige Stelle im Plugin, die aus
 * (Quell-URL, Zielgröße, Custom Fields) die fertige URL zusammensetzt.
 * Wird sowohl vom Thumbnail-Hook (RemoteThumbnailUrlSubscriber) als auch vom
 * Basis-URL-Decorator (ImagorMediaUrlGenerator, Issue #7) genutzt.
 *
 * Watermark-Ansatz: imagors label()-Filter mit deutschem Klartext statt Icon,
 * optional kombiniert mit dem watermark()-Filter für ein Logo-Badge (Issue #29).
 *
 * WICHTIG (Issue #32, v1.7.0-Bugfix): Das Logo wird NICHT über einen
 * verschachtelten imagor-Resize-Aufruf ("watermark(https://imagor/unsafe/WxH/...)")
 * vorab skaliert. Eine live getestete zweite absolute https://-URL als
 * Filter-Argument wurde irgendwo zwischen Shopware und imagor gemangelt/entschärft
 * (das Muster "funktion(https://...)" sieht wie ein SSRF-/Injection-Versuch aus)
 * und kam nie intakt bei imagor an — kein Log-Eintrag, kein Fehler, einfach
 * stillschweigend kein Wasserzeichen. Stattdessen wird das über den
 * Shopware-Medien-Picker gewählte Logo direkt (schema-los, wie das Hauptbild)
 * referenziert; der Admin muss es bereits in der gewünschten Zielgröße hochladen.
 * URLs werden aktuell im "unsafe"-Modus (unsigniert) erzeugt — ob die produktive
 * imagor-Instanz signierte Pfade erzwingt, wird bei der Infrastruktur (Issue #8)
 * entschieden und hier bei Bedarf nachgezogen.
 */
class ImagorUrlBuilder
{
    // ACHTUNG: Diese Config-Keys dürfen NIEMALS geändert werden
    private const CONFIG_KEY_ENABLED       = 'WSCSWPluginAiSeoTools.config.imagorLabelingEnabled';
    private const CONFIG_KEY_BASE_URL      = 'WSCSWPluginAiSeoTools.config.imagorBaseUrl';
    private const CONFIG_KEY_LOGO_MEDIA_ID = 'WSCSWPluginAiSeoTools.config.imagorLogoMediaId';
    private const CONFIG_KEY_LOGO_POSITION = 'WSCSWPluginAiSeoTools.config.imagorLogoPosition';
    private const CONFIG_KEY_LOGO_WIDTH    = 'WSCSWPluginAiSeoTools.config.imagorLogoWidth';
    private const CONFIG_KEY_LOGO_HEIGHT   = 'WSCSWPluginAiSeoTools.config.imagorLogoHeight';
    private const CONFIG_KEY_LOGO_ALPHA    = 'WSCSWPluginAiSeoTools.config.imagorLogoAlpha';
    private const CONFIG_KEY_GAP           = 'WSCSWPluginAiSeoTools.config.imagorLogoTextGap';
    private const CONFIG_KEY_MARGIN        = 'WSCSWPluginAiSeoTools.config.imagorMargin';
    private const CONFIG_KEY_LABEL_SIZE    = 'WSCSWPluginAiSeoTools.config.imagorLabelSize';
    private const CONFIG_KEY_LABEL_COLOR   = 'WSCSWPluginAiSeoTools.config.imagorLabelColor';
    private const CONFIG_KEY_LABEL_TEXT    = 'WSCSWPluginAiSeoTools.config.imagorLabelText';
    private const CONFIG_KEY_LABEL_ALPHA   = 'WSCSWPluginAiSeoTools.config.imagorLabelAlpha';

    private const AI_LABELS = [
        CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED     => 'KI-generiert',
        CustomFieldsInstaller::MEDIA_AI_TYPE_PARTIALLY_GENERATED => 'Teilweise KI-generiert',
        CustomFieldsInstaller::MEDIA_AI_TYPE_AI_MODIFIED         => 'KI-verändert',
    ];

    private const AI_LABEL_FALLBACK = 'KI-Inhalt';

    private const DEFAULT_LOGO_WIDTH  = 80;
    private const DEFAULT_LOGO_HEIGHT = 24;
    // Standard-Abstand zwischen Logo und Text (px), wenn ein Logo gesetzt ist.
    private const DEFAULT_LOGO_TEXT_GAP = 8;
    private const DEFAULT_LOGO_ALPHA  = 0;
    private const DEFAULT_MARGIN      = 10;
    private const DEFAULT_LABEL_SIZE  = 16;
    private const DEFAULT_LABEL_COLOR = 'white';
    private const DEFAULT_LABEL_ALPHA = 10;
    private const DEFAULT_POSITION    = 'bottom-right';

    // Eckenname => [xSign, ySign]. Positiv = Abstand vom linken/oberen Rand,
    // negativ = Abstand vom rechten/unteren Rand (gleiche Konvention wie
    // imagors label()/watermark()-Filter selbst).
    private const POSITIONS = [
        'top-left'     => [1, 1],
        'top-right'    => [-1, 1],
        'bottom-left'  => [1, -1],
        'bottom-right' => [-1, -1],
    ];

    /** @var array<string, bool> media_folder_id (hex) => keep_aspect_ratio */
    private array $keepAspectRatioCache = [];

    /**
     * @param EntityRepository<EntityCollection<Entity>> $mediaRepository
     */
    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly EntityRepository $mediaRepository,
        private readonly RequestStack $requestStack,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<string, mixed>|null $customFields Custom Fields des Media-Entity
     *
     * @return string|null null wenn die Kennzeichnung deaktiviert ist, keine
     *                      imagor-Basis-URL konfiguriert ist oder der aktuelle Request
     *                      aus dem Admin-API-Kontext kommt (Bild-URL bleibt unverändert)
     */
    public function build(
        string $sourceUrl,
        ?int $width,
        ?int $height,
        ?array $customFields,
        ?string $salesChannelId = null,
        ?string $mediaFolderId = null
    ): ?string {
        // Issue #41: Im Admin (Media-Modul etc.) sollen immer die Original-Bilder ohne
        // Wasserzeichen erscheinen, damit Logo/Text getestet werden können, ohne dass die
        // Verwaltung selbst "verändert" aussieht. Nur Storefront/Store-API bekommen die
        // Kennzeichnung — beide laufen über denselben AbstractMediaUrlGenerator/
        // ResolveRemoteThumbnailUrlExtension, daher die Unterscheidung hier zentral.
        if ($this->isAdminApiRequest()) {
            return null;
        }

        if (!$this->isEnabled($salesChannelId)) {
            return null;
        }

        $baseUrl = $this->getBaseUrl($salesChannelId);
        if ($baseUrl === null) {
            return null;
        }

        // Issue #44/#47/#50: Breite UND Höhe kommen aus der Ordner-Thumbnail-Konfiguration
        // (nominelle Werte für die dort üblichen Bildformate), nicht aus dem tatsächlichen
        // Seitenverhältnis des jeweiligen Bildes. Bei keepAspectRatio=true (Ordner-Setting,
        // siehe ThumbnailService::calculateThumbnailSize()) daher wie Shopwares eigener
        // Remote-Thumbnail-Fallback-Pattern (z-shopware.yaml: "...?width={width}...", ohne
        // {height}) nur nach Breite skalieren ("Wx0" — Höhe automatisch, kein Box-Zwang, kein
        // Crop, kein Weißraum bei abweichendem Bild-Seitenverhältnis). Ein "fit-in/WxH" würde
        // beide Dimensionen begrenzen und bei starker Abweichung (Hochformat-Bild in
        // Querformat-Box) zu einem winzigen Ergebnis führen. Bei keepAspectRatio=false bleibt
        // der harte Zuschnitt auf die volle Ordner-Box (Crop-to-Fill) unverändert. Die
        // Basis-Bild-URL (0x0) braucht das nicht, "0x0" bedeutet bei imagor bereits
        // "Originalgröße, kein Zuschnitt".
        $dimensions = $width !== null && $height !== null
            ? ($this->keepsAspectRatio($mediaFolderId) ? sprintf('%dx0', $width) : sprintf('%dx%d', $width, $height))
            : '0x0';

        $filters = $this->buildFilters($customFields, $salesChannelId);
        $filterSegment = $filters === [] ? '' : 'filters:' . implode(':', $filters) . '/';

        return sprintf(
            '%s/unsafe/%s/%s%s',
            rtrim($baseUrl, '/'),
            $dimensions,
            $filterSegment,
            $this->normalizeSourceUrl($sourceUrl)
        );
    }

    /**
     * @param array<string, mixed>|null $customFields
     *
     * @return list<string>
     */
    private function buildFilters(?array $customFields, ?string $salesChannelId): array
    {
        $labelText = $this->resolveLabelText($customFields);
        if ($labelText === null) {
            return [];
        }

        // Frei konfigurierbarer Text ersetzt die Standardtexte je KI-Typ.
        $labelText = $this->getString(self::CONFIG_KEY_LABEL_TEXT, $salesChannelId) ?? $labelText;

        [$xSign, $ySign] = self::POSITIONS[$this->getPosition($salesChannelId)] ?? self::POSITIONS[self::DEFAULT_POSITION];
        $margin = $this->getInt(self::CONFIG_KEY_MARGIN, self::DEFAULT_MARGIN, $salesChannelId);

        $filters = [];
        $logoUrl = $this->resolveLogoUrl($salesChannelId);
        $labelSize = $this->getInt(self::CONFIG_KEY_LABEL_SIZE, self::DEFAULT_LABEL_SIZE, $salesChannelId);
        $labelXOffset = $margin;
        $labelYOffset = $margin;

        if ($logoUrl !== null) {
            $logoWidth = $this->getInt(self::CONFIG_KEY_LOGO_WIDTH, self::DEFAULT_LOGO_WIDTH, $salesChannelId);
            $logoHeight = $this->getInt(self::CONFIG_KEY_LOGO_HEIGHT, self::DEFAULT_LOGO_HEIGHT, $salesChannelId);
            $logoAlpha = $this->getInt(self::CONFIG_KEY_LOGO_ALPHA, self::DEFAULT_LOGO_ALPHA, $salesChannelId);

            $filters[] = sprintf(
                'watermark(%s,%d,%d,%d)',
                $this->normalizeEmbeddedFilterUrl($logoUrl),
                $xSign * $margin,
                $ySign * $margin,
                $logoAlpha
            );

            // Text steht in einer Zeile neben dem Logo (zur Bildmitte hin). imagors label()-Filter
            // kann keinen Text drehen, daher kein senkrechter Text. Logo-Größe und Schriftgröße
            // sind getrennt einstellbar; der Text wird senkrecht zum Logo zentriert.
            $gap = max(0, $this->getInt(self::CONFIG_KEY_GAP, self::DEFAULT_LOGO_TEXT_GAP, $salesChannelId));
            $labelXOffset = $margin + $logoWidth + $gap;
            $labelYOffset = $margin + max(0, intdiv($logoHeight - $labelSize, 2)) + 1;
        }

        $labelColor = $this->normalizeColor($this->getString(self::CONFIG_KEY_LABEL_COLOR, $salesChannelId));
        $labelAlpha = $this->getInt(self::CONFIG_KEY_LABEL_ALPHA, self::DEFAULT_LABEL_ALPHA, $salesChannelId);

        $filters[] = sprintf(
            'label(%s,%d,%d,%d,%s,%d)',
            rawurlencode($labelText),
            $xSign * $labelXOffset,
            $ySign * $labelYOffset,
            $labelSize,
            $labelColor,
            $labelAlpha
        );

        return $filters;
    }

    /**
     * Fragt Shopwares eigene Pro-Ordner-Einstellung ab (Issue #47), statt sie shopweit
     * einheitlich anzunehmen. Ergebnis wird pro Request-Lebenszyklus gecacht, da dieselben
     * Ordner typischerweise für viele Thumbnails einer Seite wiederverwendet werden.
     */
    private function keepsAspectRatio(?string $mediaFolderId): bool
    {
        if ($mediaFolderId === null) {
            return true;
        }

        if (isset($this->keepAspectRatioCache[$mediaFolderId])) {
            return $this->keepAspectRatioCache[$mediaFolderId];
        }

        $value = $this->connection->fetchOne(
            'SELECT mfc.keep_aspect_ratio
             FROM media_folder mf
             INNER JOIN media_folder_configuration mfc ON mfc.id = mf.media_folder_configuration_id
             WHERE mf.id = :mediaFolderId',
            ['mediaFolderId' => Uuid::fromHexToBytes($mediaFolderId)]
        );

        // Ordner ohne eigene Konfiguration (oder nicht gefunden) -> Shopwares
        // Schema-Default (keepAspectRatio = true) übernehmen.
        return $this->keepAspectRatioCache[$mediaFolderId] = $value === false ? true : (bool) $value;
    }

    private function resolveLogoUrl(?string $salesChannelId): ?string
    {
        $mediaId = $this->getString(self::CONFIG_KEY_LOGO_MEDIA_ID, $salesChannelId);
        if ($mediaId === null) {
            return null;
        }

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), Context::createDefaultContext())->get($mediaId);

        if (!$media instanceof MediaEntity) {
            return null;
        }

        return $media->getUrl();
    }

    /**
     * Wird von ImagorMediaUrlGenerator genutzt, um die Logo-Medien-URL von der eigenen
     * Wrapping-Logik auszunehmen (Issue #35): Ohne diese Ausnahme liefert media.repository
     * für das Logo selbst bereits eine imagor-URL zurück (der Decorator wrappt JEDE
     * Medien-URL), die dann verschachtelt im watermark()-Filter-Argument landet — dasselbe
     * Strukturproblem wie Issue #32.
     *
     * Prüft nur den global (Sales-Channel-unabhängig) konfigurierten Wert, siehe
     * Einschränkung im Klassen-Docblock von ImagorMediaUrlGenerator (dort ist kein
     * Sales-Channel-Kontext verfügbar).
     */
    public function isConfiguredLogoMediaId(string $mediaId): bool
    {
        return $this->getString(self::CONFIG_KEY_LOGO_MEDIA_ID, null) === $mediaId;
    }

    /**
     * @param array<string, mixed>|null $customFields
     */
    private function resolveLabelText(?array $customFields): ?string
    {
        if ($customFields === null) {
            return null;
        }

        $aiType = $customFields[CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE] ?? null;

        // Admin hat explizit "kein KI-Inhalt" bestätigt -> nie eine Kennzeichnung anzeigen,
        // unabhängig vom automatischen ai_status.
        if ($aiType === CustomFieldsInstaller::MEDIA_AI_TYPE_NOT_AI_CONFIRMED) {
            return null;
        }

        if (is_string($aiType) && isset(self::AI_LABELS[$aiType])) {
            return self::AI_LABELS[$aiType];
        }

        // Automatisch erkannt, aber vom Admin noch nicht klassifiziert
        // -> generischer Hinweis statt gar keiner Kennzeichnung.
        if (($customFields[CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS] ?? null) === true) {
            return self::AI_LABEL_FALLBACK;
        }

        return null;
    }

    /**
     * Wandelt den Wert des Farbwählers (#rrggbb, #rgb, #rrggbbaa, rgb()/rgba()) in das
     * Format um, das imagor in der URL versteht: Hex OHNE "#" (ein "#" wäre in der URL ein
     * Fragment-Anfang und imagor erkennt "%23ff0000" nicht). Farbnamen (z. B. "white") aus
     * älteren Einstellungen bleiben gültig. Die Transparenz steuert das eigene Alpha-Feld,
     * ein Alpha-Anteil der Farbe wird daher verworfen.
     */
    private function normalizeColor(?string $color): string
    {
        if ($color === null) {
            return self::DEFAULT_LABEL_COLOR;
        }

        $color = strtolower(trim($color));

        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $color, $m) === 1) {
            return strlen($m[1]) === 8 ? substr($m[1], 0, 6) : $m[1];
        }

        if (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,[^)]*)?\)$/', $color, $m) === 1) {
            return sprintf('%02x%02x%02x', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }

        if (preg_match('/^[a-z]{3,20}$/', $color) === 1) {
            return $color;
        }

        return self::DEFAULT_LABEL_COLOR;
    }

    private function normalizeSourceUrl(string $sourceUrl): string
    {
        return preg_replace('#^https?://#', '', $sourceUrl) ?? $sourceUrl;
    }

    /**
     * Bereitet eine URL vor, die als Argument INNERHALB eines Filters (aktuell nur
     * watermark()) eingebettet wird — im Unterschied zu normalizeSourceUrl() wird hier
     * zusätzlich die Query-String entfernt (Issue #38): Ein rohes "?" mitten im
     * äußeren Pfad wird von allem, was den String als reguläre URL behandelt (Browser,
     * Lazy-Load-JS, Twig), als Beginn der Query-String der ÄUSSEREN Ressource gelesen
     * (Standard-URL-Semantik) — alles danach (restliche Filter, Bildpfad) rutscht aus
     * dem Pfad und kommt nie bei imagor an. Die äußere Bild-URL selbst (am Pfadende)
     * ist davon nicht betroffen, siehe normalizeSourceUrl().
     */
    private function normalizeEmbeddedFilterUrl(string $url): string
    {
        $withoutScheme = $this->normalizeSourceUrl($url);

        return explode('?', $withoutScheme, 2)[0];
    }

    private function isAdminApiRequest(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return false;
        }

        $scopes = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []);

        return is_array($scopes) && in_array(ApiRouteScope::ID, $scopes, true);
    }

    private function isEnabled(?string $salesChannelId): bool
    {
        $value = $this->systemConfigService->get(self::CONFIG_KEY_ENABLED, $salesChannelId);

        // Config-Wert existiert erst nach dem ersten Speichern im Admin — bis dahin
        // soll die Kennzeichnung wie vor Einführung des Schalters aktiv sein.
        return $value === null ? true : (bool) $value;
    }

    private function getBaseUrl(?string $salesChannelId): ?string
    {
        $baseUrl = trim((string) $this->systemConfigService->get(self::CONFIG_KEY_BASE_URL, $salesChannelId));

        return $baseUrl === '' ? null : $baseUrl;
    }

    private function getPosition(?string $salesChannelId): string
    {
        $position = (string) $this->systemConfigService->get(self::CONFIG_KEY_LOGO_POSITION, $salesChannelId);

        return isset(self::POSITIONS[$position]) ? $position : self::DEFAULT_POSITION;
    }

    private function getString(string $key, ?string $salesChannelId): ?string
    {
        $value = trim((string) $this->systemConfigService->get($key, $salesChannelId));

        return $value === '' ? null : $value;
    }

    private function getInt(string $key, int $default, ?string $salesChannelId): int
    {
        $value = $this->systemConfigService->get($key, $salesChannelId);

        return $value === null || $value === '' ? $default : (int) $value;
    }
}
