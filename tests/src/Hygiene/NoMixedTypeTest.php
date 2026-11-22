<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Hygiene;

use PHPUnit\Framework\Attributes\CoversNothing;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use WaffleTests\Commons\Data\AbstractTestCase;

use function file_get_contents;
use function is_array;
use function preg_match;
use function str_ends_with;
use function token_get_all;

use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_STRING;

/**
 * AGENTS.md section 1 forbids `mixed` in parameters, returns, properties and
 * docblock types. This guard reads every source file and fails on a `mixed`
 * native type or a `mixed` in a `@param`, `@return`, `@var` or `@property` tag.
 */
#[CoversNothing]
final class NoMixedTypeTest extends AbstractTestCase
{
    private const string TAG_PATTERN = '/@(?:param|return|var|property(?:-read|-write)?)\s+[^\n]*\bmixed\b/';

    public function testNoSourceFileDeclaresAMixedType(): void
    {
        $offenders = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../src'));

        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);

            foreach (token_get_all($source) as $token) {
                if (!is_array($token)) {
                    continue;
                }

                [$kind, $text, $line] = $token;
                $nativeMixed = $kind === T_STRING && $text === 'mixed';
                $docMixed =
                    ($kind === T_DOC_COMMENT || $kind === T_COMMENT) && preg_match(self::TAG_PATTERN, $text) === 1;

                if ($nativeMixed || $docMixed) {
                    $offenders[] = $file->getFilename() . ':' . $line;
                }
            }
        }

        self::assertSame([], $offenders, 'A source file declares a mixed type.');
    }
}
