<?php

declare(strict_types=1);

/**
 * PHP-CS-Fixer-Konfiguration (PSR-12 + AGPL-Header) für das Plugin.
 * Läuft im CI-Job "php" als Dry-Run gegen src/ und tests/.
 */
$header = <<<'HEADER'
This file is part of wsc_swplugin_aiseotools.

(c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu

This source file is subject to the GNU Affero General Public License v3
that is bundled with this source code in the file LICENSE.
HEADER;

$finder = (new PhpCsFixer\Finder())
    ->in(array_values(array_filter([__DIR__ . '/src', __DIR__ . '/tests'], 'is_dir')));

return (new PhpCsFixer\Config())
    // declare_strict_types is a risky rule
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12' => true,
        'declare_strict_types' => true,
        'ordered_imports' => true,
        'no_unused_imports' => true,
        'trailing_comma_in_multiline' => true,
        'single_quote' => true,
        'array_syntax' => ['syntax' => 'short'],
        // Enforces the AGPL v3 license header in every PHP file
        'header_comment' => [
            'header' => $header,
            'location' => 'after_declare_strict',
            'comment_type' => 'comment',
        ],
    ])
    ->setFinder($finder);
