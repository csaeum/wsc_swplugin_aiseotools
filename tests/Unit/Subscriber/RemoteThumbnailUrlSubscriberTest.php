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

namespace WSC\WSCSWPluginAiSeoTools\Tests\Unit\Subscriber;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Extension\ResolveRemoteThumbnailUrlExtension;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;
use WSC\WSCSWPluginAiSeoTools\Service\ImagorUrlBuilder;
use WSC\WSCSWPluginAiSeoTools\Subscriber\RemoteThumbnailUrlSubscriber;

class RemoteThumbnailUrlSubscriberTest extends TestCase
{
    public function testSubscribesToResolveRemoteThumbnailUrlExtension(): void
    {
        $events = RemoteThumbnailUrlSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(
            ExtensionDispatcher::pre(ResolveRemoteThumbnailUrlExtension::NAME),
            $events
        );
    }

    public function testSetsResultAndStopsPropagationWhenBuilderReturnsUrl(): void
    {
        $imagorUrlBuilder = $this->createMock(ImagorUrlBuilder::class);
        $imagorUrlBuilder->method('build')->willReturn('https://img.example.com/unsafe/100x100/shop.example/media/image.jpg');

        $subscriber = new RemoteThumbnailUrlSubscriber($imagorUrlBuilder);

        $media = new MediaEntity();
        $media->setUniqueIdentifier('media-id');
        $media->setCustomFields([CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS => true]);

        $event = new ResolveRemoteThumbnailUrlExtension(
            'https://shop.example',
            'media/image.jpg',
            '100',
            '100',
            '{mediaUrl}/{mediaPath}',
            null,
            $media
        );

        $subscriber->onResolveRemoteThumbnailUrl($event);

        $this->assertSame('https://img.example.com/unsafe/100x100/shop.example/media/image.jpg', $event->result);
        $this->assertTrue($event->isPropagationStopped());
    }

    public function testPassesMediaFolderIdFromMediaEntityToBuilder(): void
    {
        $imagorUrlBuilder = $this->createMock(ImagorUrlBuilder::class);
        $imagorUrlBuilder
            ->expects($this->once())
            ->method('build')
            ->with(
                'https://shop.example/media/image.jpg',
                100,
                100,
                null,
                null,
                'folder-id'
            )
            ->willReturn(null);

        $subscriber = new RemoteThumbnailUrlSubscriber($imagorUrlBuilder);

        $media = new MediaEntity();
        $media->setUniqueIdentifier('media-id');
        $media->setMediaFolderId('folder-id');

        $event = new ResolveRemoteThumbnailUrlExtension(
            'https://shop.example',
            'media/image.jpg',
            '100',
            '100',
            '{mediaUrl}/{mediaPath}',
            null,
            $media
        );

        $subscriber->onResolveRemoteThumbnailUrl($event);
    }

    public function testDoesNotStopPropagationWhenBuilderReturnsNull(): void
    {
        $imagorUrlBuilder = $this->createMock(ImagorUrlBuilder::class);
        $imagorUrlBuilder->method('build')->willReturn(null);

        $subscriber = new RemoteThumbnailUrlSubscriber($imagorUrlBuilder);

        $media = new MediaEntity();
        $media->setUniqueIdentifier('media-id');

        $event = new ResolveRemoteThumbnailUrlExtension(
            'https://shop.example',
            'media/image.jpg',
            '100',
            '100',
            '{mediaUrl}/{mediaPath}',
            null,
            $media
        );

        $subscriber->onResolveRemoteThumbnailUrl($event);

        $this->assertFalse($event->isPropagationStopped());
    }
}
