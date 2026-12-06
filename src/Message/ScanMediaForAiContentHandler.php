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

namespace WSC\WSCSWPluginAiSeoTools\Message;

use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;
use WSC\WSCSWPluginAiSeoTools\Service\DebugLogger;
use WSC\WSCSWPluginAiSeoTools\Service\MediaAiContentScanner;

/**
 * Verarbeitet ScanMediaForAiContentMessage asynchron im Worker.
 * Setzt FIELD_MEDIA_AI_STATUS ausschließlich auf true bei einem Treffer —
 * NIEMALS aktiv auf false, damit eine manuelle "not_ai_confirmed"-Korrektur
 * durch den Admin (FIELD_MEDIA_AI_TYPE) nicht vom nächsten Scan überschrieben wird.
 */
#[AsMessageHandler]
class ScanMediaForAiContentHandler
{
    /**
     * @param EntityRepository<EntityCollection<Entity>> $mediaRepository
     */
    public function __construct(
        private readonly EntityRepository $mediaRepository,
        private readonly MediaAiContentScanner $scanner,
        private readonly DebugLogger $logger,
    ) {
    }

    public function __invoke(ScanMediaForAiContentMessage $message): void
    {
        $context = Context::createDefaultContext();

        $media = $this->mediaRepository->search(new Criteria([$message->getMediaId()]), $context)->first();

        if (!$media instanceof MediaEntity) {
            $this->logger->debug('C2PA-Scan: Medium nicht gefunden: ' . $message->getMediaId());
            return;
        }

        // Private Medien (z. B. interne Admin-Uploads) sind nicht Teil der
        // Storefront-Kennzeichnungspflicht und werden übersprungen.
        if ($media->isPrivate() || $media->getPath() === null) {
            return;
        }

        if (!$this->scanner->hasAiDigitalSourceType($media->getPath())) {
            return;
        }

        $this->logger->debug('C2PA-Scan: KI-Herkunft erkannt für Medium ' . $media->getId());

        $this->mediaRepository->update([[
            'id' => $media->getId(),
            'customFields' => [CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS => true],
        ]], $context);
    }
}
