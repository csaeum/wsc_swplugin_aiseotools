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

namespace WSC\WSCSWPluginAiSeoTools\Tests\Unit\Service;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WSC\WSCSWPluginAiSeoTools\Service\DebugLogger;
use WSC\WSCSWPluginAiSeoTools\Service\MediaAiContentScanner;

class MediaAiContentScannerTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function sourceTypeProvider(): array
    {
        $base = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

        return [
            'trained algorithmic media' => [$base . 'trainedAlgorithmicMedia', true],
            'composite with trained algorithmic media' => [$base . 'compositeWithTrainedAlgorithmicMedia', true],
            'algorithmic media' => [$base . 'algorithmicMedia', true],
            'digital capture is not AI' => [$base . 'digitalCapture', false],
        ];
    }

    #[DataProvider('sourceTypeProvider')]
    public function testDetectsAiSourceTypeInManifest(string $sourceType, bool $expected): void
    {
        // The manifest comes from json_decode() of the c2patool output, so the URL contains plain slashes
        $manifest = [
            'active_manifest' => 'urn:uuid:test',
            'manifests' => [
                'urn:uuid:test' => [
                    'assertions' => [
                        ['label' => 'c2pa.actions', 'data' => ['actions' => [['action' => 'c2pa.created', 'digitalSourceType' => $sourceType]]]],
                    ],
                ],
            ],
        ];

        $this->assertSame($expected, $this->manifestContainsAiSourceType($manifest));
    }

    public function testEmptyManifestIsNotAi(): void
    {
        $this->assertFalse($this->manifestContainsAiSourceType([]));
    }

    /**
     * @param array<mixed> $manifest
     */
    private function manifestContainsAiSourceType(array $manifest): bool
    {
        $scanner = new MediaAiContentScanner(
            $this->createMock(FilesystemOperator::class),
            $this->createMock(DebugLogger::class),
        );

        $method = new \ReflectionMethod($scanner, 'manifestContainsAiSourceType');

        return (bool) $method->invoke($scanner, $manifest);
    }
}
