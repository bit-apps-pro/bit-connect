<?php

namespace BitApps\BitConnect\Tests\Conventions;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No `<noscript>` goes through kses.
 *
 * WordPress 7.2 rebuilt `wp_kses()` on the HTML API. When that parser finds an
 * opening `<noscript>`, it stops and drops all of the content after the tag,
 * even when `noscript` is in the allowed tags. In 1.2.1 the admin page sent
 * its `<noscript>` notice and the app root through `wp_kses()` together, so
 * the root disappeared and every admin screen was blank on 7.2 (fixed in
 * 1.2.2, see `Views/Body.php`).
 *
 * The suite stubs `wp_kses()` as a pass-through, so a render test cannot see
 * this. The rule is checked in the source instead:
 *
 * - no kses call has `noscript` anywhere in its arguments, and
 * - no allowed-tags array has a `'noscript'` key, because such a key is only
 *   useful for content that holds the tag.
 *
 * Echo a `<noscript>` notice on its own, escaped with `esc_html__()`.
 *
 * @internal
 *
 * @coversNothing
 */
final class KsesNoscriptTest extends TestCase
{
    private const KSES_FUNCTIONS = ['wp_kses', 'wp_kses_post', 'wp_kses_data'];

    public function testNoKsesCallReceivesNoscript(): void
    {
        $violations = [];

        foreach (self::sourceFiles() as $file) {
            foreach (self::violations((string) file_get_contents($file)) as $line => $reason) {
                $violations[] = self::relative($file) . ':' . $line . ' ' . $reason;
            }
        }

        self::assertSame(
            [],
            $violations,
            "WordPress 7.2's wp_kses() drops everything after an opening <noscript>. Echo the notice outside kses."
        );
    }

    /**
     * The scanner finds the 1.2.1 markup that blanked the admin, so a broken
     * scanner cannot make the test above pass without checking anything.
     */
    public function testScannerFindsTheMarkupThatBlankedTheAdmin(): void
    {
        $blankedAdmin = <<<'PHP'
<?php
$allowedTags = ['noscript' => [], 'div' => ['id' => []]];
echo wp_kses(
    <<<'HTML'
<noscript>You need to enable JavaScript to run this app.</noscript>
<div id=bit-apps-root></div>
HTML,
    $allowedTags
);
PHP;

        self::assertSame(
            [
                2 => "allowed-tags key 'noscript'",
                3 => 'wp_kses() argument holds noscript',
            ],
            self::violations($blankedAdmin)
        );
    }

    public function testScannerAcceptsANoticeEchoedOutsideKses(): void
    {
        $fixed = <<<'PHP'
<?php
echo '<noscript>' . esc_html__('You need to enable JavaScript to run this app.', 'bit-connect') . '</noscript>';
echo wp_kses('<div id=bit-apps-root></div>', ['div' => ['id' => []]]);
echo wp_kses_post($content);
$this->wp_kses('<noscript>');
PHP;

        self::assertSame([], self::violations($fixed));
    }

    /**
     * @return array<int,string> line => reason
     */
    private static function violations(string $source): array
    {
        $tokens = token_get_all($source);
        $count = \count($tokens);
        $found = [];

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];

            if (!\is_array($token)) {
                continue;
            }

            if ($token[0] === T_CONSTANT_ENCAPSED_STRING && strtolower(trim($token[1], '\'"')) === 'noscript') {
                $found[$token[2]] = "allowed-tags key 'noscript'";

                continue;
            }

            if ($token[0] !== T_STRING || !\in_array(strtolower($token[1]), self::KSES_FUNCTIONS, true)) {
                continue;
            }

            // A method or a declaration of the same name is not the core function.
            $previous = self::neighbour($tokens, $i, -1);

            if (\is_array($previous) && \in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }

            $open = self::neighbourIndex($tokens, $i, 1);

            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }

            if (stripos(self::argumentText($tokens, $open), 'noscript') !== false) {
                $found[$token[2]] = $token[1] . '() argument holds noscript';
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * The source text between the call's opening parenthesis and its match.
     *
     * @param list<array|string> $tokens
     */
    private static function argumentText(array $tokens, int $open): string
    {
        $depth = 0;
        $text = '';
        $count = \count($tokens);

        for ($i = $open; $i < $count; ++$i) {
            $piece = \is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];

            if (\in_array($piece, ['(', '[', '{'], true) || (\is_array($tokens[$i]) && \in_array($tokens[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                ++$depth;
            } elseif (\in_array($piece, [')', ']', '}'], true)) {
                --$depth;
            }

            $text .= $piece;

            if ($depth === 0) {
                break;
            }
        }

        return $text;
    }

    /**
     * @param list<array|string> $tokens
     *
     * @return null|array|string
     */
    private static function neighbour(array $tokens, int $index, int $step)
    {
        $found = self::neighbourIndex($tokens, $index, $step);

        return $found === null ? null : $tokens[$found];
    }

    /**
     * The index of the nearest token in the direction of $step that is not
     * whitespace or a comment.
     *
     * @param list<array|string> $tokens
     */
    private static function neighbourIndex(array $tokens, int $index, int $step): ?int
    {
        for ($i = $index + $step; isset($tokens[$i]); $i += $step) {
            if (\is_array($tokens[$i]) && \in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function sourceFiles(): array
    {
        $root = \dirname(__DIR__, 2) . '/backend';
        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private static function relative(string $path): string
    {
        return substr($path, \strlen(\dirname(__DIR__, 2)) + 1);
    }
}
