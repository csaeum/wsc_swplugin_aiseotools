<?php

declare(strict_types=1);

/*
 * Fails when PHP code contains die/exit or calls of var_dump, print_r, dd or dump.
 * die, exit and var_dump are blockers in the Shopware Store review; the others are
 * forbidden by the project rules (no debug output in final code).
 * Uses the PHP tokenizer, so comments, strings and methods with the same name do not match.
 *
 * Usage: php forbidden-calls.php [directory ...]   (default: src)
 */

const FORBIDDEN_CALLS = ['var_dump', 'print_r', 'dd', 'dump'];

$roots = array_slice($argv, 1) ?: ['src'];
$findings = 0;

foreach ($roots as $root) {
    if (!is_dir($root)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents($file->getPathname())),
            static fn ($t): bool => !is_array($t)
                || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_EXIT) {
                fwrite(STDERR, sprintf("%s:%d: forbidden statement %s\n", $file->getPathname(), $token[2], $token[1]));
                ++$findings;
                continue;
            }
            if (!in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $name = strtolower(ltrim($token[1], '\\'));
            $next = $tokens[$i + 1] ?? null;
            $prev = $tokens[$i - 1] ?? null;
            $isMember = is_array($prev) && in_array(
                $prev[0],
                [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW],
                true
            );
            if ($next === '(' && !$isMember && in_array($name, FORBIDDEN_CALLS, true)) {
                fwrite(STDERR, sprintf("%s:%d: forbidden call %s()\n", $file->getPathname(), $token[2], $name));
                ++$findings;
            }
        }
    }
}

if ($findings > 0) {
    fwrite(STDERR, sprintf("%d forbidden statement(s) found.\n", $findings));
    exit(1);
}
echo "No forbidden statements found.\n";
