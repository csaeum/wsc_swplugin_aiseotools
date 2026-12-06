<?php declare(strict_types=1);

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
