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

namespace WSC\WSCSWPluginAiSeoTools\Tests\Unit\Media;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Core\Application\AbstractMediaUrlGenerator;
use Shopware\Core\Content\Media\Core\Params\UrlParams;
use Shopware\Core\Content\Media\Core\Params\UrlParamsSource;
use WSC\WSCSWPluginAiSeoTools\Media\ImagorMediaUrlGenerator;
use WSC\WSCSWPluginAiSeoTools\Service\ImagorUrlBuilder;

class ImagorMediaUrlGeneratorTest extends TestCase
{
    public function testReplacesUrlForMediaWithCustomFieldsMatch(): void
    {
        $mediaId = 'abc123';

        $inner = $this->createMock(AbstractMediaUrlGenerator::class);
        $inner->method('generate')->willReturn([$mediaId => 'https://shop.example/media/image.jpg']);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['media_id' => $mediaId, 'custom_fields' => '{"wsc_ai_seo_media_ai_status":true}'],
        ]);

        $imagorUrlBuilder = $this->createMock(ImagorUrlBuilder::class);
        $imagorUrlBuilder
            ->expects($this->once())
            ->method('build')
            ->with('https://shop.example/media/image.jpg', null, null, ['wsc_ai_seo_media_ai_status' => true])
            ->willReturn('https://img.example.com/unsafe/0x0/shop.example/media/image.jpg');

        $generator = new ImagorMediaUrlGenerator($inner, $connection, $imagorUrlBuilder);

        $paths = [$mediaId => new UrlParams($mediaId, UrlParamsSource::MEDIA, 'media/image.jpg', null, 'image/jpeg')];

        $urls = $generator->generate($paths);

        $this->assertSame('https://img.example.com/unsafe/0x0/shop.example/media/image.jpg', $urls[$mediaId]);
    }

    public function testFallsBackToInnerUrlWhenNoCustomFieldsMatch(): void
    {
        $mediaId = 'abc123';

        $inner = $this->createMock(AbstractMediaUrlGenerator::class);
        $inner->method('generate')->willReturn([$mediaId => 'https://shop.example/media/image.jpg']);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);

        $imagorUrlBuilder = $this->createMock(ImagorUrlBuilder::class);
        $imagorUrlBuilder->method('build')->willReturn(null);

        $generator = new ImagorMediaUrlGenerator($inner, $connection, $imagorUrlBuilder);

        $paths = [$mediaId => new UrlParams($mediaId, UrlParamsSource::MEDIA, 'media/image.jpg', null, 'image/jpeg')];

        $urls = $generator->generate($paths);

        $this->assertSame('https://shop.example/media/image.jpg', $urls[$mediaId]);
    }

    public function testDoesNotWrapConfiguredLogoMediaUrl(): void
    {
        $logoMediaId = 'abc123';

        $inner = $this->createMock(AbstractMediaUrlGenerator::class);
        $inner->method('generate')->willReturn([$logoMediaId => 'https://shop.example/media/logo.png']);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);

        $imagorUrlBuilder = $this->createMock(ImagorUrlBuilder::class);
        $imagorUrlBuilder->method('isConfiguredLogoMediaId')->with($logoMediaId)->willReturn(true);
        $imagorUrlBuilder->expects($this->never())->method('build');

        $generator = new ImagorMediaUrlGenerator($inner, $connection, $imagorUrlBuilder);

        $paths = [$logoMediaId => new UrlParams($logoMediaId, UrlParamsSource::MEDIA, 'media/logo.png', null, 'image/png')];

        $urls = $generator->generate($paths);

        $this->assertSame('https://shop.example/media/logo.png', $urls[$logoMediaId]);
    }

    public function testDoesNotTouchThumbnailSourceEntries(): void
    {
        $thumbnailId = 'thumb-1';

        $inner = $this->createMock(AbstractMediaUrlGenerator::class);
        $inner->method('generate')->willReturn([$thumbnailId => 'https://shop.example/thumbnail/image_100x100.jpg']);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllAssociative');

        $imagorUrlBuilder = $this->createMock(ImagorUrlBuilder::class);
        $imagorUrlBuilder->expects($this->never())->method('build');

        $generator = new ImagorMediaUrlGenerator($inner, $connection, $imagorUrlBuilder);

        $paths = [$thumbnailId => new UrlParams($thumbnailId, UrlParamsSource::THUMBNAIL, 'thumbnail/image_100x100.jpg', null, null)];

        $urls = $generator->generate($paths);

        $this->assertSame('https://shop.example/thumbnail/image_100x100.jpg', $urls[$thumbnailId]);
    }
}
