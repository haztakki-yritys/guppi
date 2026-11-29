<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Changes only the lines whose settings changed, so the comments and
 * layout people wrote stay put, and falls back to a full dump
 * whenever the edited text would not read back the same.
 */
readonly class YamlEditService
{
    public function __construct(
        private int $inlineFromDepth = 6,
    ) {}

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    public function edit(string $text, array $before, array $after): string
    {
        $lineEnding = str_contains($text, "\r\n") ? "\r\n" : "\n";

        $edited = $this->editedOrNull(str_replace("\r\n", "\n", $text), $before, $after) ?? $this->dump($after);

        return str_replace("\n", $lineEnding, $edited);
    }

    /**
     * @param  array<array-key, mixed>  $after
     */
    public function dump(array $after): string
    {
        return Yaml::dump($after, $this->inlineFromDepth, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    private function editedOrNull(string $text, array $before, array $after): ?string
    {
        try {
            $lines = $this->editMapping($this->lines($text), 0, $before, $after);

            $edited = rtrim(implode("\n", $lines), "\n") . "\n";

            return $this->isSame(Yaml::parse($edited) ?? [], $after) ? $edited : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function lines(string $text): array
    {
        return $text === '' ? [] : explode("\n", rtrim($text, "\n"));
    }

    /**
     * @param  list<string>  $lines
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<string>
     */
    private function editMapping(array $lines, int $depth, array $before, array $after): array
    {
        $indent = $this->mappingIndent($lines);

        $blocks = $this->blocks($lines, $indent);

        $edited = array_slice($lines, 0, $blocks === [] ? count($lines) : $blocks[0]['start']);

        foreach ($blocks as $position => $block) {
            $edited = [...$edited, ...$this->editBlock($lines, $block, $indent, $depth, $before, $after)];

            $gapEnd = $blocks[$position + 1]['start'] ?? count($lines);

            $edited = [...$edited, ...array_slice($lines, $block['end'], $gapEnd - $block['end'])];
        }

        $separator = $this->separatesTopLevelKeys($depth, $lines, $edited, $blocks) ? [''] : [];

        return [...$edited, ...$this->addedKeys($separator, $indent, $depth, $before, $after)];
    }

    /**
     * @param  list<string>  $lines
     * @param  array{key: array-key, start: int, end: int}  $block
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<string>
     */
    private function editBlock(array $lines, array $block, int $indent, int $depth, array $before, array $after): array
    {
        $key = $block['key'];

        $original = array_slice($lines, $block['start'], $block['end'] - $block['start']);

        if (! array_key_exists($key, $after)) {
            return [];
        }

        if ($this->isSame($before[$key] ?? null, $after[$key])) {
            return $original;
        }

        if ($this->canEditInside($original, $before[$key] ?? null, $after[$key])) {
            return [
                $original[0],
                ...$this->editMapping(array_slice($original, 1), $depth + 1, $before[$key], $after[$key]),
            ];
        }

        return $this->withCommentKept($this->dumpKey($key, $after[$key], $indent, $depth), $original[0]);
    }

    /**
     * @param  list<string>  $original
     */
    private function canEditInside(array $original, mixed $before, mixed $after): bool
    {
        return
            count($original) > 1
            && $this->isMapping($before)
            && $this->isMapping($after)
            && $this->valueOnKeyLine($original[0]) === '';
    }

    /**
     * @param  list<string>  $separator
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<string>
     */
    private function addedKeys(array $separator, int $indent, int $depth, array $before, array $after): array
    {
        $added = [];

        foreach ($after as $key => $value) {
            if (array_key_exists($key, $before)) {
                continue;
            }

            $added = [...$added, ...$separator, ...$this->dumpKey($key, $value, $indent, $depth)];
        }

        return $added;
    }

    /**
     * Follows the file's own habit of a blank
     * line between top-level sections, which
     * a freshly dumped file does not have.
     *
     * @param  list<string>  $lines
     * @param  list<string>  $edited
     * @param  list<array{key: array-key, start: int, end: int}>  $blocks
     */
    private function separatesTopLevelKeys(int $depth, array $lines, array $edited, array $blocks): bool
    {
        if ($depth !== 0 || $edited === [] || trim((string) end($edited)) === '') {
            return false;
        }

        foreach (array_slice($blocks, 1) as $block) {
            if (trim($lines[$block['start'] - 1]) === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function dumpKey(int|string $key, mixed $value, int $indent, int $depth): array
    {
        $dumped = Yaml::dump(
            [$key => $value],
            max(1, $this->inlineFromDepth - $depth),
            2,
            Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE,
        );

        return array_map(fn (string $line) => str_repeat(' ', $indent) . $line, $this->lines($dumped));
    }

    /**
     * @param  list<string>  $dumped
     * @return list<string>
     */
    private function withCommentKept(array $dumped, string $originalKeyLine): array
    {
        $comment = $this->commentOn($originalKeyLine);

        if ($comment !== '') {
            $dumped[0] .= " {$comment}";
        }

        return $dumped;
    }

    /**
     * @param  list<string>  $lines
     * @return list<array{key: array-key, start: int, end: int}>
     */
    private function blocks(array $lines, int $indent): array
    {
        $blocks = [];

        foreach ($lines as $number => $line) {
            if (
                $this->isBlankOrComment($line)
                || $this->indentOf($line) > $indent
                || $this->isSequenceItemAt($line, $indent)
            ) {
                continue;
            }

            $blocks[] = ['key' => $this->keyOn($line, $indent), 'start' => $number];
        }

        return array_map(
            fn (array $block, int $position) => [
                ...$block,
                'end' => $this->blockEnd($lines, $block['start'], $blocks[$position + 1]['start'] ?? count($lines)),
            ],
            $blocks,
            array_keys($blocks),
        );
    }

    /**
     * Blank and comment lines just before
     * the next key usually describe that
     * key, so they stay with it.
     *
     * @param  list<string>  $lines
     */
    private function blockEnd(array $lines, int $start, int $nextStart): int
    {
        $end = $nextStart;

        while ($end > ($start + 1) && $this->isBlankOrComment($lines[$end - 1])) {
            $end--;
        }

        return $end;
    }

    private function keyOn(string $line, int $indent): int|string
    {
        if ($this->indentOf($line) !== $indent || preg_match($this->keyPattern(), $line, $matches) !== 1) {
            throw new RuntimeException("Cannot find a key on “{$line}”.");
        }

        $parsed = Yaml::parse("{$matches[1]}: null");

        if (! is_array($parsed) || count($parsed) !== 1) {
            throw new RuntimeException("Cannot read the key on “{$line}”.");
        }

        return array_key_first($parsed);
    }

    private function keyPattern(): string
    {
        return '/^\s*("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^\s#\'"?\-{\[][^#]*?|-\S[^#]*?)\s*:(?:\s|$)/';
    }

    private function valueOnKeyLine(string $line): string
    {
        preg_match($this->keyPattern(), $line, $matches);

        return trim($this->withoutComment(substr($line, strlen($matches[0] ?? $line))));
    }

    private function commentOn(string $line): string
    {
        return trim(substr($line, strlen($this->withoutComment($line))));
    }

    private function withoutComment(string $line): string
    {
        $quote = null;

        foreach (str_split($line) as $position => $character) {
            if ($quote !== null) {
                $quote = $character === $quote ? null : $quote;

                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;
            }

            if ($character === '#' && ($position === 0 || ctype_space($line[$position - 1]))) {
                return rtrim(substr($line, 0, $position));
            }
        }

        return $line;
    }

    /**
     * @param  list<string>  $lines
     */
    private function mappingIndent(array $lines): int
    {
        foreach ($lines as $line) {
            if (! $this->isBlankOrComment($line) && ! $this->isDocumentStart($line)) {
                return $this->indentOf($line);
            }
        }

        return 0;
    }

    private function isSequenceItemAt(string $line, int $indent): bool
    {
        return $this->indentOf($line) === $indent && preg_match('/^\s*-(\s|$)/', $line) === 1;
    }

    private function isBlankOrComment(string $line): bool
    {
        return trim($line) === '' || str_starts_with(ltrim($line), '#') || $this->isDocumentStart($line);
    }

    private function isDocumentStart(string $line): bool
    {
        return rtrim($line) === '---';
    }

    private function indentOf(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, ' '));
    }

    private function isMapping(mixed $value): bool
    {
        return is_array($value) && $value !== [] && ! array_is_list($value);
    }

    private function isSame(mixed $first, mixed $second): bool
    {
        if (! is_array($first) || ! is_array($second)) {
            return $first === $second;
        }

        if (array_is_list($first) !== array_is_list($second) || count($first) !== count($second)) {
            return false;
        }

        foreach ($first as $key => $value) {
            if (! array_key_exists($key, $second) || ! $this->isSame($value, $second[$key])) {
                return false;
            }
        }

        return array_is_list($first) ? array_keys($first) === array_keys($second) : true;
    }
}
