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

use Shopware\Core\Content\Media\Event\MediaUploadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use WSC\WSCSWPluginAiSeoTools\Message\ScanMediaForAiContentMessage;

/**
 * Löst bei jedem Medien-Upload (Admin UND API — media.uploaded wird von beiden
 * Wegen ausgelöst) einen asynchronen C2PA-Scan aus. Tut selbst nichts
 * Blockierendes, damit der Upload-Vorgang nicht spürbar verzögert wird.
 */
class MediaUploadSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly MessageBusInterface $messageBus)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MediaUploadedEvent::class => 'onMediaUploaded',
        ];
    }

    public function onMediaUploaded(MediaUploadedEvent $event): void
    {
        $this->messageBus->dispatch(new ScanMediaForAiContentMessage($event->getMediaId()));
    }
}
