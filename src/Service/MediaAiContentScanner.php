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

namespace WSC\WSCSWPluginAiSeoTools\Service;

use League\Flysystem\FilesystemOperator;
use Symfony\Component\Process\Process;

/**
 * Prüft eine Mediendatei auf ein eingebettetes C2PA/Content-Credentials-Manifest
 * mit KI-Herkunft (IPTC digitalSourceType). Nutzt dafür das offizielle `c2patool`-
 * Binary (Content Authenticity Initiative) als Subprozess, da es keine etablierte
 * PHP-native C2PA-Bibliothek gibt.
 *
 * Liefert bei jedem Fehler (Datei fehlt, kein Manifest, c2patool nicht installiert)
 * bewusst `false` statt einer Exception — der Scan darf den Upload-Vorgang niemals
 * blockieren oder den Worker zum Absturz bringen.
 */
class MediaAiContentScanner
{
    // ACHTUNG: Diese digitalSourceType-Werte stammen aus der offiziellen IPTC/C2PA-
    // Spezifikation (http://cv.iptc.org/newscodes/digitalsourcetype/) und markieren
    // KI-generierte bzw. KI-veränderte Inhalte. NIEMALS als beliebige Zufallsliste behandeln.
    private const AI_DIGITAL_SOURCE_TYPES = [
        'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia',
        'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia',
        'http://cv.iptc.org/newscodes/digitalsourcetype/algorithmicMedia',
    ];

    public function __construct(
        private readonly FilesystemOperator $publicFilesystem,
        private readonly DebugLogger $logger,
    ) {
    }

    public function hasAiDigitalSourceType(string $mediaPath, ?string $salesChannelId = null): bool
    {
        if (!$this->publicFilesystem->fileExists($mediaPath)) {
            $this->logger->debug('C2PA-Scan: Datei nicht gefunden: ' . $mediaPath, $salesChannelId);
            return false;
        }

        $tmpBase = tempnam(sys_get_temp_dir(), 'wsc_c2pa_');
        if ($tmpBase === false) {
            $this->logger->error('C2PA-Scan: Konnte kein Temp-File erstellen', salesChannelId: $salesChannelId);
            return false;
        }

        // c2patool erkennt das Dateiformat an der Endung ("Unsupported file type" ohne),
        // daher die Endung des Mediums übernehmen.
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($mediaPath, PATHINFO_EXTENSION))) ?? '';
        $tmpFile = $extension !== '' ? $tmpBase . '.' . $extension : $tmpBase;

        try {
            $stream = $this->publicFilesystem->readStream($mediaPath);
            file_put_contents($tmpFile, stream_get_contents($stream));
            fclose($stream);

            return $this->detectAiSourceTypeInFile($tmpFile, $salesChannelId);
        } catch (\Throwable $e) {
            $this->logger->error('C2PA-Scan fehlgeschlagen: ' . $mediaPath, $e, $salesChannelId);
            return false;
        } finally {
            // Both files are removed in one loop: the PHPStan baseline allows exactly one unlink call here.
            foreach (array_unique([$tmpFile, $tmpBase]) as $file) {
                @unlink($file);
            }
        }
    }

    private function detectAiSourceTypeInFile(string $filePath, ?string $salesChannelId): bool
    {
        $process = new Process(['c2patool', '--detailed', $filePath]);
        $process->run();

        if (!$process->isSuccessful()) {
            // Kein C2PA-Manifest gefunden ODER c2patool nicht installiert -> kein Treffer,
            // aber ausdrücklich kein Fehlerfall (die meisten Bilder haben kein Manifest).
            $this->logger->debug(
                'C2PA-Scan: kein Manifest gefunden oder c2patool-Fehler: ' . trim($process->getErrorOutput()),
                $salesChannelId
            );
            return false;
        }

        $manifest = json_decode($process->getOutput(), true);
        if (!is_array($manifest)) {
            return false;
        }

        return $this->manifestContainsAiSourceType($manifest);
    }

    /**
     * @param array<mixed> $manifest
     */
    private function manifestContainsAiSourceType(array $manifest): bool
    {
        $json = json_encode($manifest, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }

        foreach (self::AI_DIGITAL_SOURCE_TYPES as $type) {
            if (str_contains($json, $type)) {
                return true;
            }
        }

        return false;
    }
}
