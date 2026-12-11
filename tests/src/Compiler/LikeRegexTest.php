<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Compiler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Waffle\Commons\Data\Compiler\LikeRegex;
use WaffleTests\Commons\Data\AbstractTestCase;

use function hrtime;
use function json_encode;
use function preg_match;
use function preg_quote;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;

/**
 * The linear-cost `LIKE` compilation (S-A05-02): it must keep the meaning of the
 * greedy regex it replaces on every pattern and value, and must not backtrack.
 */
#[CoversClass(LikeRegex::class)]
final class LikeRegexTest extends AbstractTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function compiledFormProvider(): iterable
    {
        yield 'no wildcard' => ['abc', '^abc$'];
        yield 'empty pattern' => ['', '^$'];
        yield 'single underscore' => ['a_c', '^a.c$'];
        yield 'one wildcard' => ['a%c', '^a.*c$'];
        yield 'leading and trailing' => ['%a%', '^(?>.*?a).*$'];
        yield 'metacharacters escaped' => ['%a.b(c)%', '^(?>.*?a\.b\(c\)).*$'];
        yield 'slash escaped' => ['a/b', '^a\/b$'];
        yield 'runs collapsed' => ['%%a%%%b', '^(?>.*?a).*b$'];
    }

    #[DataProvider('compiledFormProvider')]
    public function testCompiledForm(string $pattern, string $regex): void
    {
        self::assertSame($regex, LikeRegex::compile($pattern));
    }

    /**
     * Every pattern of up to 4 characters over {a, b, newline, ., %, _} against
     * every value of up to 4 characters over {a, b, newline, .}: the atomic form
     * matches exactly what the former greedy form matched.
     */
    public function testMatchesExactlyWhatTheGreedyFormMatched(): void
    {
        $patterns = self::words(['a', 'b', "\n", '.', '%', '_'], 4);
        $values = self::words(['a', 'b', "\n", '.'], 4);
        $checked = 0;

        foreach ($patterns as $pattern) {
            $greedy = '/' . self::greedy($pattern) . '/';
            $atomic = '/' . LikeRegex::compile($pattern) . '/';
            foreach ($values as $value) {
                $expected = preg_match($greedy, $value) === 1;
                if ((preg_match($atomic, $value) === 1) !== $expected) {
                    self::fail(sprintf('Pattern %s on value %s differs.', json_encode($pattern), json_encode($value)));
                }
                $checked++;
            }
        }

        self::assertSame(1555 * 341, $checked);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function semanticsProvider(): iterable
    {
        yield 'contains' => ['%ob%', 'bob', true];
        yield 'prefix' => ['jo%', 'john', true];
        yield 'prefix miss' => ['jo%', 'ajohn', false];
        yield 'suffix' => ['%hn', 'john', true];
        yield 'overlapping segments' => ['%aba%aba%', 'ababa', false];
        yield 'overlapping segments, room' => ['%aba%aba%', 'abaaba', true];
        yield 'repeated segment' => ['%a%a%a%a', str_repeat('a', 4), true];
        yield 'repeated segment, too short' => ['%a%a%a%a', 'aaa', false];
        yield 'underscore counts one' => ['%a_c%', 'xabcx', true];
        yield 'literal dot' => ['a.c', 'abc', false];
    }

    #[DataProvider('semanticsProvider')]
    public function testLikeSemantics(string $pattern, string $value, bool $matches): void
    {
        self::assertSame($matches, preg_match('/' . LikeRegex::compile($pattern) . '/', $value) === 1);
        self::assertSame($matches, preg_match('/' . self::greedy($pattern) . '/', $value) === 1);
    }

    public function testAWildcardHeavyPatternDoesNotBacktrack(): void
    {
        $value = str_repeat('a', 5000) . 'c';
        $regex = '/' . LikeRegex::compile('%a%a%a%a%a%a%a%a') . '/';

        $started = hrtime(true);
        $matched = preg_match($regex, $value);
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        self::assertSame(0, $matched, 'A clean no-match, not a PCRE limit error.');
        self::assertLessThan(50, $elapsedMs);
    }

    /** The greedy compilation the component shipped before S-A05-02. */
    private static function greedy(string $pattern): string
    {
        while (str_contains($pattern, '%%')) {
            $pattern = str_replace('%%', '%', $pattern);
        }

        return '^' . str_replace(['%', '_'], ['.*', '.'], preg_quote($pattern, '/')) . '$';
    }

    /**
     * @param list<string> $alphabet
     *
     * @return list<string>
     */
    private static function words(array $alphabet, int $maxLength): array
    {
        $words = [''];
        $current = [''];
        for ($length = 0; $length < $maxLength; $length++) {
            $next = [];
            foreach ($current as $prefix) {
                foreach ($alphabet as $letter) {
                    $next[] = $prefix . $letter;
                }
            }
            $words = [...$words, ...$next];
            $current = $next;
        }

        return $words;
    }
}
