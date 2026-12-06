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
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;

class CustomFieldsInstallerTest extends TestCase
{
    private EntityRepository $customFieldSetRepository;
    private EntityRepository $customFieldSetRelationRepository;
    private EntityRepository $customFieldRepository;
    private Connection $connection;
    private CustomFieldsInstaller $installer;
    private Context $context;

    protected function setUp(): void
    {
        $this->customFieldSetRepository = $this->createMock(EntityRepository::class);
        $this->customFieldSetRelationRepository = $this->createMock(EntityRepository::class);
        $this->customFieldRepository = $this->createMock(EntityRepository::class);
        $this->connection = $this->createMock(Connection::class);

        $this->installer = new CustomFieldsInstaller(
            $this->customFieldSetRepository,
            $this->customFieldSetRelationRepository,
            $this->customFieldRepository,
            $this->connection
        );

        $this->context = Context::createDefaultContext();
    }

    public function testInstallUpsertsAllCustomFieldSets(): void
    {
        $this->mockNoExistingSet();
        $this->mockNoExistingField();

        $upsertedNames = [];
        $this->customFieldSetRepository
            ->expects($this->exactly(3))
            ->method('upsert')
            ->with(
                $this->callback(function (array $data) use (&$upsertedNames): bool {
                    $upsertedNames[] = $data[0]['name'] ?? null;
                    return true;
                }),
                $this->isInstanceOf(Context::class)
            );

        $this->installer->install($this->context);

        $this->assertSame(['wsc_ai_seo_p_seo', 'wsc_ai_seo_geo', 'wsc_ai_seo_media_ai'], $upsertedNames);
    }

    public function testInstallCreatesAllProductGeoAndMediaFields(): void
    {
        $this->mockExistingSet('some-set-id');
        $this->mockNoExistingField();

        $createdNames = [];
        $this->customFieldRepository
            ->expects($this->exactly(6))
            ->method('create')
            ->with(
                $this->callback(function (array $data) use (&$createdNames): bool {
                    $createdNames[] = $data[0]['name'] ?? null;
                    return true;
                }),
                $this->isInstanceOf(Context::class)
            );

        $this->installer->install($this->context);

        foreach (
            [
                'wsc_ai_seo_canonical_behavior',
                'wsc_ai_seo_canonical_custom_url',
                'wsc_ai_seo_robots_tag',
                'wsc_ai_seo_geo_defined_terms',
                'wsc_ai_seo_media_ai_status',
                'wsc_ai_seo_media_ai_type',
            ] as $expectedName
        ) {
            $this->assertContains($expectedName, $createdNames);
        }
    }

    public function testAddRelationsDoesNothingWhenNoSetFound(): void
    {
        $this->mockNoExistingSet();

        $this->customFieldSetRelationRepository
            ->expects($this->never())
            ->method('upsert');

        $this->installer->addRelations($this->context);
    }

    public function testAddRelationsCreatesProductGeoAndMediaRelations(): void
    {
        $this->mockExistingSet('set-id');

        $relationIdSearchResult = $this->createMock(IdSearchResult::class);
        $relationIdSearchResult->method('firstId')->willReturn(null);
        $this->customFieldSetRelationRepository->method('searchIds')->willReturn($relationIdSearchResult);

        $entityNames = [];
        $this->customFieldSetRelationRepository
            ->expects($this->exactly(4))
            ->method('upsert')
            ->with(
                $this->callback(function (array $data) use (&$entityNames): bool {
                    $entityNames[] = $data[0]['entityName'] ?? null;
                    return true;
                }),
                $this->isInstanceOf(Context::class)
            );

        $this->installer->addRelations($this->context);

        // Reihenfolge: product-Set (product), geo-Set (product + category), media-Set (media)
        $this->assertSame(['product', 'product', 'category', 'media'], $entityNames);
    }

    public function testFieldKeysArePublicConstants(): void
    {
        // Sicherstellen, dass Konstanten öffentlich zugänglich und korrekt sind
        $this->assertSame('wsc_ai_seo_canonical_behavior', CustomFieldsInstaller::FIELD_CANONICAL_BEHAVIOR);
        $this->assertSame('wsc_ai_seo_canonical_custom_url', CustomFieldsInstaller::FIELD_CANONICAL_CUSTOM_URL);
        $this->assertSame('wsc_ai_seo_robots_tag', CustomFieldsInstaller::FIELD_ROBOTS_TAG);
        $this->assertSame('wsc_ai_seo_media_ai_status', CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS);
        $this->assertSame('wsc_ai_seo_media_ai_type', CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE);
        $this->assertSame('wsc_ai_seo_geo_defined_terms', CustomFieldsInstaller::FIELD_GEO_DEFINED_TERMS);
    }

    public function testMediaAiTypeValuesArePublicConstants(): void
    {
        $this->assertSame('fully_generated', CustomFieldsInstaller::MEDIA_AI_TYPE_FULLY_GENERATED);
        $this->assertSame('partially_generated', CustomFieldsInstaller::MEDIA_AI_TYPE_PARTIALLY_GENERATED);
        $this->assertSame('ai_modified', CustomFieldsInstaller::MEDIA_AI_TYPE_AI_MODIFIED);
        $this->assertSame('not_ai_confirmed', CustomFieldsInstaller::MEDIA_AI_TYPE_NOT_AI_CONFIRMED);
    }

    private function mockNoExistingSet(): void
    {
        $idSearchResult = $this->createMock(IdSearchResult::class);
        $idSearchResult->method('firstId')->willReturn(null);
        $this->customFieldSetRepository->method('searchIds')->willReturn($idSearchResult);
    }

    private function mockExistingSet(string $setId): void
    {
        $idSearchResult = $this->createMock(IdSearchResult::class);
        $idSearchResult->method('firstId')->willReturn($setId);
        $this->customFieldSetRepository->method('searchIds')->willReturn($idSearchResult);
    }

    private function mockNoExistingField(): void
    {
        $searchResult = $this->createMock(EntitySearchResult::class);
        $searchResult->method('first')->willReturn(null);
        $this->customFieldRepository->method('search')->willReturn($searchResult);
    }
}
