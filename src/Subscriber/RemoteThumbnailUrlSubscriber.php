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

use Shopware\Core\Content\Media\Extension\ResolveRemoteThumbnailUrlExtension;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use WSC\WSCSWPluginAiSeoTools\Service\ImagorUrlBuilder;

/**
 * Ersetzt Shopwares Standard-Thumbnail-URL-Auflösung durch eine imagor-URL,
 * sobald `shopware.media.remote_thumbnails.enable` aktiv ist (Shop-Infrastruktur,
 * siehe Issue #9 — nicht Teil dieses Plugins).
 *
 * WICHTIG: Registrierung läuft über Shopwares Extension-Mechanismus
 * (ExtensionDispatcher::pre), NICHT über ein klassisches Symfony-Event.
 * Nach Setzen von $event->result MUSS stopPropagation() aufgerufen werden,
 * sonst überschreibt Shopwares Standard-Pattern-Ersetzung das Ergebnis wieder.
 */
class RemoteThumbnailUrlSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ImagorUrlBuilder $imagorUrlBuilder,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ExtensionDispatcher::pre(ResolveRemoteThumbnailUrlExtension::NAME) => 'onResolveRemoteThumbnailUrl',
        ];
    }

    public function onResolveRemoteThumbnailUrl(ResolveRemoteThumbnailUrlExtension $event): void
    {
        $customFields = $event->mediaEntity instanceof MediaEntity
            ? $event->mediaEntity->getCustomFields()
            : null;

        $mediaFolderId = $event->mediaEntity instanceof MediaEntity
            ? $event->mediaEntity->getMediaFolderId()
            : null;

        $sourceUrl = str_starts_with($event->mediaPath, 'http')
            ? $event->mediaPath
            : rtrim($event->mediaUrl, '/') . '/' . ltrim($event->mediaPath, '/');

        $url = $this->imagorUrlBuilder->build(
            $sourceUrl,
            (int) $event->width,
            (int) $event->height,
            $customFields,
            null,
            $mediaFolderId
        );

        if ($url === null) {
            return;
        }

        $event->result = $url;
        $event->stopPropagation();
    }
}
