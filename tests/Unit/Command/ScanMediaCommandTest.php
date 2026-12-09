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

namespace WSC\WSCSWPluginAiSeoTools\Tests\Unit\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaEntity;
use WSC\WSCSWPluginAiSeoTools\Command\ScanMediaCommand;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;

class ScanMediaCommandTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $customFields
     */
    private function media(bool $private, ?string $path, string $mime, ?array $customFields): MediaEntity
    {
        $media = new MediaEntity();
        $media->setUniqueIdentifier('m1');
        $media->setPrivate($private);
        $media->setPath($path);
        $media->setMimeType($mime);
        $media->setCustomFields($customFields);

        return $media;
    }

    /**
     * @return array<string, array{bool, ?string, string, ?array<string, mixed>, bool, ?string}>
     */
    public static function mediaProvider(): array
    {
        $status = CustomFieldsInstaller::FIELD_MEDIA_AI_STATUS;
        $type = CustomFieldsInstaller::FIELD_MEDIA_AI_TYPE;

        return [
            'plain public image is scanned' => [false, 'media/a.jpg', 'image/jpeg', null, false, null],
            'private is skipped' => [true, 'media/a.jpg', 'image/jpeg', null, false, 'private'],
            'without path is skipped' => [false, null, 'image/jpeg', null, false, 'private'],
            'pdf is skipped' => [false, 'media/a.pdf', 'application/pdf', null, false, 'no-image'],
            'already detected is skipped' => [false, 'media/a.jpg', 'image/jpeg', [$status => true], false, 'classified'],
            'manual type is skipped' => [false, 'media/a.jpg', 'image/jpeg', [$type => 'not_ai_confirmed'], false, 'classified'],
            'empty manual type is scanned' => [false, 'media/a.jpg', 'image/jpeg', [$type => ''], false, null],
            'force rescans detected' => [false, 'media/a.jpg', 'image/jpeg', [$status => true], true, null],
            'force rescans manual type' => [false, 'media/a.jpg', 'image/jpeg', [$type => 'not_ai_confirmed'], true, null],
            'force never scans private' => [true, 'media/a.jpg', 'image/jpeg', null, true, 'private'],
            'force never scans non image' => [false, 'media/a.pdf', 'application/pdf', null, true, 'no-image'],
        ];
    }

    /**
     * @param array<string, mixed>|null $customFields
     */
    #[DataProvider('mediaProvider')]
    public function testSkipReason(bool $private, ?string $path, string $mime, ?array $customFields, bool $force, ?string $expected): void
    {
        $this->assertSame($expected, ScanMediaCommand::skipReason($this->media($private, $path, $mime, $customFields), $force));
    }
}
