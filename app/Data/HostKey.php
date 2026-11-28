<?php

declare(strict_types=1);

namespace App\Data;

use App\Exceptions\HostKeyException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use SensitiveParameter;

readonly class HostKey
{
    public function __construct(
        #[SensitiveParameter]
        public string $privateKey,
        public string $publicKey,
    ) {}

    public static function generate(): self
    {
        $folder = sys_get_temp_dir() . '/guppi-host-key-' . bin2hex(random_bytes(8));

        File::ensureDirectoryExists($folder, 0700);

        try {
            $result = Process::run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', '', '-f', "{$folder}/key"]);

            if ($result->failed()) {
                throw HostKeyException::withSshKeygen();
            }

            return new self(File::get("{$folder}/key"), self::withoutComment(File::get("{$folder}/key.pub")));
        } finally {
            File::deleteDirectory($folder);
        }
    }

    private static function withoutComment(string $publicKey): string
    {
        return implode(' ', array_slice(preg_split('/\s+/', trim($publicKey)) ?: [], 0, 2));
    }
}
