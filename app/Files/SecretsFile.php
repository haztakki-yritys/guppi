<?php

declare(strict_types=1);

namespace App\Files;

use App\Exceptions\SecretsFileException;
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Support\Facades\File;

class SecretsFile
{
    /**
     * @var array<string, string>|null
     */
    private ?array $values = null;

    public function __construct(
        public readonly string $path,
    ) {}

    public function find(string $name): ?string
    {
        $value = $this->values()[$name] ?? null;

        return $value === '' ? null : $value;
    }

    public function put(string $name, string $value): void
    {
        $this->ensureIsNotALink();

        $lines = File::exists($this->path) ? explode("\n", rtrim(File::get($this->path), "\n")) : [];

        $line = $name . '=' . $this->quoted($value);

        $existing = array_find_key(
            $lines,
            fn (string $current) => preg_match('/^\s*(export\s+)?' . preg_quote($name, '/') . '\s*=/', $current) === 1,
        );

        if ($existing === null) {
            $lines[] = $line;
        } else {
            $lines[$existing] = $line;
        }

        $this->writePrivately(implode("\n", $lines) . "\n");

        $this->values = null;
    }

    /**
     * The new contents go into a file only this user can read, which then replaces
     * the old one, so a secret is never briefly readable by others.
     */
    private function writePrivately(string $contents): void
    {
        File::ensureDirectoryExists(dirname($this->path), 0700);

        $temporary = $this->path . '.guppi-' . bin2hex(random_bytes(4));

        $previousUmask = umask(0077);

        try {
            File::put($temporary, $contents);
        } finally {
            umask($previousUmask);
        }

        chmod($temporary, 0600);

        if (! rename($temporary, $this->path)) {
            File::delete($temporary);

            throw SecretsFileException::unwritable($this->path);
        }
    }

    /**
     * A repository could ship the file as a link to somewhere else,
     * which Guppi would then rewrite, so links are refused.
     */
    private function ensureIsNotALink(): void
    {
        if (is_link($this->path)) {
            throw SecretsFileException::isALink($this->path);
        }
    }

    /**
     * @return array<string, string>
     */
    private function values(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        if (! File::exists($this->path)) {
            return $this->values = [];
        }

        try {
            return $this->values = Dotenv::parse(File::get($this->path));
        } catch (InvalidFileException) {
            throw SecretsFileException::at($this->path);
        }
    }

    private function quoted(string $value): string
    {
        return '"' . addcslashes($value, '"\\$') . '"';
    }
}
