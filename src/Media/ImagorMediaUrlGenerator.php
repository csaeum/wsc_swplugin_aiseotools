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

namespace WSC\WSCSWPluginAiSeoTools\Media;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Media\Core\Application\AbstractMediaUrlGenerator;
use Shopware\Core\Content\Media\Core\Params\UrlParams;
use Shopware\Core\Content\Media\Core\Params\UrlParamsSource;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use WSC\WSCSWPluginAiSeoTools\Service\ImagorUrlBuilder;

/**
 * Dekoriert Shopwares Standard-URL-Generator für Medien, damit auch die
 * Basis-Media-URL (nicht nur die Thumbnails, siehe RemoteThumbnailUrlSubscriber)
 * über imagor mit KI-Wasserzeichen ausgeliefert wird. Ohne diesen Decorator würde
 * das <img src>-Fallback im Storefront-Template weiterhin auf das unmarkierte
 * Original zeigen (verifiziert gegen developer.shopware.com/.../use-media-thumbnails.html).
 *
 * WICHTIGE Einschränkung: generate() bekommt ausschließlich UrlParams
 * (id, path, updatedAt, mimeType) OHNE Context/Sprache — das ist eine
 * Core-API-Grenze, kein Bug hier. Der Batch-Lookup der Custom Fields liest
 * deshalb bewusst nur die Systemsprache (Defaults::LANGUAGE_SYSTEM) — exakt
 * die Sprache, in die ScanMediaForAiContentHandler per
 * Context::createDefaultContext() schreibt. Pflegt ein Admin ai_type nur in
 * einer Fremdsprache, kann die Kennzeichnung hier im Randfall verzögert
 * sichtbar werden; eine vollständige Sprachketten-Auflösung ohne Context wäre
 * nur über einen zusätzlichen Kernel-Umweg möglich und steht in keinem
 * Verhältnis zum Nutzen.
 */
class ImagorMediaUrlGenerator extends AbstractMediaUrlGenerator
{
    public function __construct(
        private readonly AbstractMediaUrlGenerator $inner,
        private readonly Connection $connection,
        private readonly ImagorUrlBuilder $imagorUrlBuilder,
    ) {
    }

    public function generate(array $paths): array
    {
        $urls = $this->inner->generate($paths);

        $mediaParams = array_filter(
            $paths,
            static fn (UrlParams $params): bool => $params->source === UrlParamsSource::MEDIA
        );

        if ($mediaParams === []) {
            return $urls;
        }

        $customFieldsById = $this->fetchCustomFields(array_map(
            static fn (UrlParams $params): string => $params->id,
            $mediaParams
        ));

        foreach ($mediaParams as $key => $params) {
            if (!isset($urls[$key])) {
                continue;
            }

            // Issue #35: Die Logo-Medien-URL selbst nie wrappen, sonst landet eine
            // verschachtelte imagor-URL als watermark()-Filter-Argument (siehe #32).
            if ($this->imagorUrlBuilder->isConfiguredLogoMediaId($params->id)) {
                continue;
            }

            $customFields = $customFieldsById[$params->id] ?? null;
            $imagorUrl = $this->imagorUrlBuilder->build($urls[$key], null, null, $customFields);

            if ($imagorUrl !== null) {
                $urls[$key] = $imagorUrl;
            }
        }

        return $urls;
    }

    /**
     * @param array<string> $mediaIds
     *
     * @return array<string, array<string, mixed>>
     */
    private function fetchCustomFields(array $mediaIds): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(media_id)) AS media_id, custom_fields
             FROM media_translation
             WHERE media_id IN (:mediaIds)
               AND language_id = :systemLanguageId
               AND custom_fields IS NOT NULL',
            [
                'mediaIds' => Uuid::fromHexToBytesList($mediaIds),
                'systemLanguageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
            ],
            [
                'mediaIds' => ArrayParameterType::BINARY,
            ]
        );

        $result = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string) $row['custom_fields'], true);
            if (is_array($decoded)) {
                $result[$row['media_id']] = $decoded;
            }
        }

        return $result;
    }
}
