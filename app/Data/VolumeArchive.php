<?php

declare(strict_types=1);

namespace App\Data;

use App\Exceptions\BackupException;
use Illuminate\Support\Collection;

readonly class VolumeArchive
{
    /**
     * @param  list<string>  $members
     */
    public function __construct(
        private array $members,
    ) {
        $this->ensureEveryMemberStaysInside();
    }

    public static function fromListing(string $listing): self
    {
        return new self(array_values(array_filter(explode("\n", $listing), fn (string $line) => trim($line) !== '')));
    }

    /**
     * The backup script archives each volume from its Docker mountpoint,
     * relative to the root, so each file in the archive sits inside
     * var/lib/docker/volumes/<name>/_data for its own volume.
     *
     * @return list<string>
     */
    public function volumes(): array
    {
        return Collection::make($this->members)
            ->map(fn (string $member) => preg_match($this->volumePattern(), $member, $matches) === 1
                ? $matches[1]
                : null)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function fileCount(): int
    {
        return count(array_filter($this->members, fn (string $member) => ! str_ends_with($member, '/')));
    }

    public function folderOf(string $volume): string
    {
        return "var/lib/docker/volumes/{$volume}/_data";
    }

    public function depthOf(string $volume): int
    {
        return substr_count($this->folderOf($volume), '/') + 1;
    }

    /**
     * Someone with the server's upload key could add an archive whose
     * paths climb out of the volume, which tar would then write.
     */
    private function ensureEveryMemberStaysInside(): void
    {
        foreach ($this->members as $member) {
            if (str_starts_with($member, '/') || in_array('..', explode('/', $member), true)) {
                throw BackupException::unsafeArchive($member);
            }
        }
    }

    private function volumePattern(): string
    {
        return '#^var/lib/docker/volumes/([A-Za-z0-9][A-Za-z0-9_.-]*)/_data(/|$)#';
    }
}
