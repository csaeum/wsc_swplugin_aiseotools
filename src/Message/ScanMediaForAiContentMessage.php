<?php declare(strict_types=1);

namespace WSC\WSCSWPluginAiSeoTools\Message;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/**
 * Löst den asynchronen C2PA-Scan für ein einzelnes, frisch hochgeladenes Medium aus.
 * `AsyncMessageInterface` routet die Message automatisch auf den Shopware-Standard-
 * Transport "async" (siehe Shopware\Core\Framework\Resources\config\packages\framework.yaml),
 * der bereits vom bestehenden Worker-Container konsumiert wird.
 */
class ScanMediaForAiContentMessage implements AsyncMessageInterface
{
    public function __construct(private readonly string $mediaId)
    {
    }

    public function getMediaId(): string
    {
        return $this->mediaId;
    }
}
