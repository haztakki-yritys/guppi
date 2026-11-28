<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\Architecture;

readonly class ServerOrder
{
    /**
     * @param  list<string>  $sshKeyNames
     */
    public function __construct(
        public string $name,
        public string $location,
        public string $type,
        public string $image,
        public array $sshKeyNames,
        public Architecture $architecture = Architecture::X86,
    ) {}

    public function dockerArchitecture(): string
    {
        return $this->architecture->dockerPlatform();
    }
}
