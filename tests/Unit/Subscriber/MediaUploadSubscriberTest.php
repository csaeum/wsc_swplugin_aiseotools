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
use Shopware\Core\Content\Media\Event\MediaUploadedEvent;
use Shopware\Core\Framework\Context;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use WSC\WSCSWPluginAiSeoTools\Message\ScanMediaForAiContentMessage;
use WSC\WSCSWPluginAiSeoTools\Subscriber\MediaUploadSubscriber;

class MediaUploadSubscriberTest extends TestCase
{
    public function testSubscribesToMediaUploadedEvent(): void
    {
        $events = MediaUploadSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(MediaUploadedEvent::class, $events);
    }

    public function testOnMediaUploadedDispatchesScanMessageWithMediaId(): void
    {
        $mediaId = 'test-media-id-123';

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(function (ScanMediaForAiContentMessage $message) use ($mediaId): bool {
                return $message->getMediaId() === $mediaId;
            }))
            ->willReturn(new Envelope(new ScanMediaForAiContentMessage($mediaId)));

        $subscriber = new MediaUploadSubscriber($messageBus);
        $subscriber->onMediaUploaded(new MediaUploadedEvent($mediaId, Context::createDefaultContext()));
    }
}
