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

namespace WSC\WSCSWPluginAiSeoTools\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;
use WSC\WSCSWPluginAiSeoTools\Service\ImagorUrlBuilder;

class ImagorUrlBuilderTest extends TestCase
{
    public function testReturnsNullWithoutConfiguredBaseUrl(): void
    {
        $builder = $this->createBuilder([]);

        $this->assertNull($builder->build('https://shop.example/media/image.jpg', 400, 400, null));
    }

    public function testReturnsNullWhenLabelingDisabledEvenWithBaseUrlConfigured(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLabelingEnabled' => false,
        ]);

        $this->assertNull($builder->build('https://shop.example/media/image.jpg', 400, 400, null));
    }

    public function testBuildsPlainUrlWithoutCustomFields(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, null);

        // Reine Breiten-Skalierung ("Wx0") bildet Shopwares eigenen Remote-Thumbnail-
        // Fallback-Pattern nach (Issue #50, z-shopware.yaml: "...?width={width}...", ohne
        // {height}) — kein Box-Zwang auf beide Dimensionen wie bei "fit-in/WxH".
        $this->assertSame('https://img.example.com/unsafe/400x0/shop.example/media/image.jpg', $url);
    }

    public function testUsesWidthOnlyScalingWhenMediaFolderKeepsAspectRatio(): void
    {
        $builder = $this->createBuilder(
            ['imagorBaseUrl' => 'https://img.example.com'],
            [],
            null,
            ['0123456789abcdef0123456789abcdef' => true]
        );

        $url = $builder->build('https://shop.example/media/image.jpg', 330, 185, null, null, '0123456789abcdef0123456789abcdef');

        // Issue #50: Breite und Höhe sind nominelle Ordner-Thumbnail-Werte, kein tatsächliches
        // Bild-Seitenverhältnis — "fit-in/WxH" würde bei starker Abweichung (Hochformat-Bild in
        // Querformat-Box) zu einem winzigen Ergebnis führen. Stattdessen nur nach Breite skalieren.
        $this->assertSame('https://img.example.com/unsafe/330x0/shop.example/media/image.jpg', $url);
    }

    public function testSkipsFitInWhenMediaFolderDoesNotKeepAspectRatio(): void
    {
        // Issue #47: "Bildseitenverhältnis beibehalten" ist eine Pro-Ordner-Einstellung —
        // Ordner mit deaktiviertem Flag erwarten weiterhin Crop-to-Fill wie Shopwares
        // eigene lokale Thumbnail-Generierung.
        $builder = $this->createBuilder(
            ['imagorBaseUrl' => 'https://img.example.com'],
            [],
            null,
            ['0123456789abcdef0123456789abcdef' => false]
        );

        $url = $builder->build('https://shop.example/media/image.jpg', 330, 185, null, null, '0123456789abcdef0123456789abcdef');

        $this->assertSame('https://img.example.com/unsafe/330x185/shop.example/media/image.jpg', $url);
    }

    public function testBuildsUrlWithoutDimensionsUsesZeroByZero(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', null, null, null);

        $this->assertStringContainsString('/unsafe/0x0/', $url);
        $this->assertStringNotContainsString('fit-in', $url);
    }

    public function testFullyGeneratedAddsLabelFilter(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringContainsString('filters:label(', $url);
        $this->assertStringContainsString(rawurlencode('KI-generiert'), $url);
    }

    public function testPartiallyGeneratedAddsLabelFilter(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_PARTIALLY_GENERATED,
        ]);

        $this->assertStringContainsString(rawurlencode('Teilweise KI-generiert'), $url);
    }

    public function testAiModifiedAddsLabelFilter(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_AI_MODIFIED,
        ]);

        $this->assertStringContainsString(rawurlencode('KI-verändert'), $url);
    }

    public function testNotAiConfirmedNeverAddsLabelEvenIfAutoStatusIsTrue(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS => true,
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_NOT_AI_CONFIRMED,
        ]);

        $this->assertStringNotContainsString('filters:label(', $url);
    }

    public function testAutoDetectedWithoutManualClassificationUsesFallbackLabel(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS => true,
        ]);

        $this->assertStringContainsString(rawurlencode('KI-Inhalt'), $url);
    }

    public function testNoAiIndicationAtAllProducesNoLabel(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, []);

        $this->assertStringNotContainsString('filters:label(', $url);
    }

    public function testDefaultPositionIsBottomRightWithMarginAppliedToLabel(): void
    {
        $builder = $this->createBuilder(['imagorBaseUrl' => 'https://img.example.com']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringContainsString('label(' . rawurlencode('KI-generiert') . ',-10,-10,16,white,10)', $url);
    }

    public function testCustomPositionTopLeftUsesPositiveOffsets(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLogoPosition' => 'top-left',
        ]);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringContainsString('label(' . rawurlencode('KI-generiert') . ',10,10,16,white,10)', $url);
    }

    public function testAddsWatermarkFilterAndPositionsLabelNextToLogoWhenLogoMediaConfigured(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLogoMediaId' => 'logo-media-id',
            'imagorLogoHeight' => 24,
            'imagorMargin' => 10,
        ], [
            'logo-media-id' => 'https://cdn.example/badge.png?ts=1754775997',
        ]);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        // Logo wird direkt (schema-los, wie das Hauptbild) referenziert — KEIN verschachtelter
        // imagor-Resize-Aufruf mehr (Issue #32: eine zweite absolute https://-URL als
        // Filter-Argument wurde live gemangelt und kam nie intakt bei imagor an).
        // Query-String der Logo-URL wird entfernt (Issue #38): ein rohes "?" mitten im
        // Pfad wird von Browser/Twig als Beginn der ÄUSSEREN Query-String gelesen, alles
        // danach rutscht aus dem Pfad und kommt nie bei imagor an.
        $this->assertStringContainsString('watermark(cdn.example/badge.png,-10,-10,0)', $url);
        $this->assertStringNotContainsString('?', $url);
        $this->assertStringNotContainsString('https://', substr($url, (int) strpos($url, 'watermark(')));
        // Text steht neben dem Logo: x = Rand + Logo-Breite + Abstand (98 = 10+80+8), Schriftgröße
        // aus der Einstellung (16), y zentriert zum Logo (15 = 10+(24-16)/2+1).
        $this->assertStringContainsString('label(' . rawurlencode('KI-generiert') . ',-98,-15,16,white,10)', $url);
        $this->assertLessThan(strpos($url, ':label('), strpos($url, 'watermark('));
    }

    public function testLabelStandsRightOfLogoInLeftCorners(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLogoMediaId' => 'logo-media-id',
            'imagorLogoPosition' => 'top-left',
            'imagorLogoWidth' => 100,
            'imagorLogoHeight' => 40,
            'imagorLabelSize' => 20,
            'imagorMargin' => 12,
        ], [
            'logo-media-id' => 'https://cdn.example/badge.png',
        ]);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringContainsString('watermark(cdn.example/badge.png,12,12,0)', $url);
        // x = 12+100+8, Schriftgröße 20, y = 12+(40-20)/2+1 = 23
        $this->assertStringContainsString('label(' . rawurlencode('KI-generiert') . ',120,23,20,white,10)', $url);
    }

    /**
     * @return array<string, array{string, int, int, int, int}>
     */
    public static function cornerProvider(): array
    {
        // Logo 40x30, Rand 12, Abstand 6, Schrift 20: Text-x = 12+40+6 = 58, Text-y = 12+(30-20)/2+1 = 18
        return [
            'top-left' => ['top-left', 12, 12, 58, 18],
            'top-right' => ['top-right', -12, 12, -58, 18],
            'bottom-left' => ['bottom-left', 12, -12, 58, -18],
            'bottom-right' => ['bottom-right', -12, -12, -58, -18],
        ];
    }

    #[DataProvider('cornerProvider')]
    public function testLogoSitsInCornerAndTextBesideItWithConfiguredGap(string $position, int $logoX, int $logoY, int $textX, int $textY): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLogoMediaId' => 'logo-media-id',
            'imagorLogoPosition' => $position,
            'imagorLogoWidth' => 40,
            'imagorLogoHeight' => 30,
            'imagorLabelSize' => 20,
            'imagorMargin' => 12,
            'imagorLogoTextGap' => 6,
        ], ['logo-media-id' => 'https://cdn.example/badge.png']);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringContainsString(sprintf('watermark(cdn.example/badge.png,%d,%d,0)', $logoX, $logoY), $url);
        $this->assertStringContainsString(sprintf('label(%s,%d,%d,20,white,10)', rawurlencode('KI-generiert'), $textX, $textY), $url);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function colorProvider(): array
    {
        return [
            'hex from color picker' => ['#1A2B3C', '1a2b3c'],
            'short hex' => ['#fff', 'fff'],
            'hex with alpha drops alpha' => ['#11223344', '112233'],
            'rgba from color picker' => ['rgba(255, 0, 128, 0.5)', 'ff0080'],
            'legacy color name' => ['White', 'white'],
            'invalid value falls back to white' => ['url(evil)', 'white'],
            'empty falls back to white' => ['', 'white'],
        ];
    }

    #[DataProvider('colorProvider')]
    public function testLabelColorIsNormalizedForImagor(string $configured, string $expected): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLabelColor' => $configured,
        ]);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringContainsString(sprintf(',16,%s,10)', $expected), $url);
    }

    public function testCustomLabelTextReplacesDefaultTexts(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLabelText' => 'Mit KI erstellt, EU',
        ]);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_PARTIALLY_GENERATED,
        ]);

        $this->assertStringContainsString('label(' . rawurlencode('Mit KI erstellt, EU') . ',', $url);
    }

    public function testCustomLabelTextNeverAppearsOnNonAiImages(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLabelText' => 'ABC',
        ]);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, []);

        $this->assertStringNotContainsString('label(', $url);
    }

    public function testUnknownLogoMediaIdIsIgnored(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLogoMediaId' => 'missing-media-id',
        ], []);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringNotContainsString('watermark(', $url);
        $this->assertStringContainsString('filters:label(', $url);
    }

    public function testCustomLabelStylingIsApplied(): void
    {
        $builder = $this->createBuilder([
            'imagorBaseUrl' => 'https://img.example.com',
            'imagorLabelSize' => 24,
            'imagorLabelColor' => '#ff0000',
            'imagorLabelAlpha' => 50,
        ]);

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertStringContainsString('label(' . rawurlencode('KI-generiert') . ',-10,-10,24,ff0000,50)', $url);
        $this->assertStringNotContainsString('#', $url);
    }

    public function testReturnsNullInAdminApiContextEvenWhenFullyConfigured(): void
    {
        $builder = $this->createBuilder(
            ['imagorBaseUrl' => 'https://img.example.com'],
            [],
            $this->createRequestWithRouteScope(ApiRouteScope::ID)
        );

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertNull($url);
    }

    public function testAppliesLabelingInStorefrontRouteScope(): void
    {
        $builder = $this->createBuilder(
            ['imagorBaseUrl' => 'https://img.example.com'],
            [],
            $this->createRequestWithRouteScope('storefront')
        );

        $url = $builder->build('https://shop.example/media/image.jpg', 400, 300, [
            CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE => CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED,
        ]);

        $this->assertNotNull($url);
        $this->assertStringContainsString('filters:label(', $url);
    }

    public function testIsConfiguredLogoMediaIdMatchesGlobalConfigValue(): void
    {
        $builder = $this->createBuilder(['imagorLogoMediaId' => 'logo-media-id']);

        $this->assertTrue($builder->isConfiguredLogoMediaId('logo-media-id'));
        $this->assertFalse($builder->isConfiguredLogoMediaId('other-media-id'));
    }

    public function testIsConfiguredLogoMediaIdIsFalseWithoutConfiguredLogo(): void
    {
        $builder = $this->createBuilder([]);

        $this->assertFalse($builder->isConfiguredLogoMediaId('some-media-id'));
    }

    /**
     * @param array<string, scalar|null> $configValues Kurze Feldnamen (ohne "WSCSWPluginAiSeoTools.config."-Prefix)
     * @param array<string, string>      $mediaUrls    mediaId => URL, für die Logo-Medien-Auflösung
     * @param array<string, bool>        $keepAspectRatioByFolder mediaFolderId => keep_aspect_ratio
     */
    private function createBuilder(
        array $configValues,
        array $mediaUrls = [],
        ?Request $currentRequest = null,
        array $keepAspectRatioByFolder = []
    ): ImagorUrlBuilder {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->method('get')->willReturnCallback(
            static function (string $key) use ($configValues) {
                $shortKey = substr($key, strrpos($key, '.') + 1);

                return $configValues[$shortKey] ?? null;
            }
        );

        $mediaRepository = $this->createMock(EntityRepository::class);
        $mediaRepository->method('search')->willReturnCallback(
            function (Criteria $criteria) use ($mediaUrls) {
                $mediaId = $criteria->getIds()[0] ?? null;
                $url = $mediaUrls[$mediaId] ?? null;

                $media = null;
                if ($url !== null) {
                    $media = new MediaEntity();
                    $media->setId($mediaId);
                    $media->setUrl($url);
                }

                $result = $this->createMock(EntitySearchResult::class);
                $result->method('get')->with($mediaId)->willReturn($media);

                return $result;
            }
        );

        $requestStack = $this->createMock(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn($currentRequest);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static function (string $sql, array $params) use ($keepAspectRatioByFolder) {
                $mediaFolderId = Uuid::fromBytesToHex($params['mediaFolderId']);

                // Doctrine::fetchOne() liefert bei MySQL-Bool-Spalten int 0/1, nicht PHP
                // bool — false steht dort für "keine Zeile gefunden" (siehe Produktivcode).
                return array_key_exists($mediaFolderId, $keepAspectRatioByFolder)
                    ? (int) $keepAspectRatioByFolder[$mediaFolderId]
                    : false;
            }
        );

        return new ImagorUrlBuilder($systemConfigService, $mediaRepository, $requestStack, $connection);
    }

    private function createRequestWithRouteScope(string ...$scopes): Request
    {
        $request = new Request();
        $request->attributes = new ParameterBag([
            PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => $scopes,
        ]);

        return $request;
    }
}
