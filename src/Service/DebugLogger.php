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

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Logger für Modul 2 (Canonical) und Modul 3 (Robots).
 *
 * Debug-Modus AN (debugLoggingEnabled = true):
 *   Alle Entscheidungspfade und Werte werden geloggt.
 *
 * Debug-Modus AUS (debugLoggingEnabled = false):
 *   Nur Fehler und Exceptions werden geloggt.
 */
class DebugLogger
{
    private const LOG_FILE = 'wsc_ai_seo_tools_debug.log';

    // ACHTUNG: Dieser Config-Key darf NIEMALS geändert werden
    private const CONFIG_KEY = 'WSCSWPluginAiSeoTools.config.debugLoggingEnabled';

    private string $logFilePath;

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        string $kernelProjectDir
    ) {
        $this->logFilePath = $kernelProjectDir . '/var/log/' . self::LOG_FILE;
    }

    /**
     * Loggt einen Debug-Eintrag.
     * Wird nur geschrieben wenn Debug-Modus aktiv ist.
     */
    public function debug(string $message, ?string $salesChannelId = null): void
    {
        if (!$this->isDebugEnabled($salesChannelId)) {
            return;
        }

        $this->write('[DEBUG] ' . $message);
    }

    /**
     * Loggt einen Fehler.
     * Wird immer geschrieben (unabhängig vom Debug-Schalter).
     */
    public function error(string $message, ?\Throwable $exception = null, ?string $salesChannelId = null): void
    {
        $entry = '[ERROR] ' . $message;

        if ($exception !== null) {
            $entry .= ' | Exception: ' . $exception->getMessage()
                . ' in ' . $exception->getFile() . ':' . $exception->getLine();
        }

        $this->write($entry);
    }

    public function isDebugEnabled(?string $salesChannelId = null): bool
    {
        return (bool) $this->systemConfigService->get(self::CONFIG_KEY, $salesChannelId);
    }

    private function write(string $message): void
    {
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n";

        try {
            file_put_contents($this->logFilePath, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Logging-Fehler dürfen die Storefront nicht zum Absturz bringen
        }
    }
}
