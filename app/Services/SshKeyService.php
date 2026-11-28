<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

readonly class SshKeyService
{
    /**
     * Keys kept only in an agent, such as 1Password's or a hardware
     * key's, have no file in ~/.ssh, so the agent is asked too.
     *
     * @return array<string, string>
     */
    public function publicKeys(): array
    {
        $keys = [];

        foreach ([...$this->keyFiles(), ...$this->agentKeys()] as $label => $key) {
            if (! in_array($this->keyBody($key), array_map($this->keyBody(...), $keys), true)) {
                $keys[$label] = $key;
            }
        }

        return $keys;
    }

    public function nameFor(string $publicKey): string
    {
        $comment = trim(implode(' ', array_slice(preg_split('/\s+/', $publicKey) ?: [], 2)));

        return $comment !== '' ? $comment : get_current_user() . '@' . gethostname();
    }

    /**
     * @return array<string, string>
     */
    private function keyFiles(): array
    {
        $keys = [];

        foreach ($this->candidateNames() as $name) {
            $path = getenv('HOME') . "/.ssh/{$name}.pub";

            if (is_file($path)) {
                $keys[$path] = trim(File::get($path));
            }
        }

        return $keys;
    }

    /**
     * @return array<string, string>
     */
    private function agentKeys(): array
    {
        if (getenv('SSH_AUTH_SOCK') === false) {
            return [];
        }

        $result = Process::run(['ssh-add', '-L']);

        if ($result->failed()) {
            return [];
        }

        $keys = [];

        foreach (array_filter(array_map(trim(...), explode("\n", $result->output()))) as $key) {
            if (str_starts_with($key, 'ssh-') || str_starts_with($key, 'ecdsa-') || str_starts_with($key, 'sk-')) {
                $keys["your SSH agent’s key “{$this->nameFor($key)}” ending " . substr($this->keyBody($key), -8)] =
                    $key;
            }
        }

        return $keys;
    }

    private function keyBody(string $key): string
    {
        return implode(' ', array_slice(preg_split('/\s+/', trim($key)) ?: [], 0, 2));
    }

    /**
     * @return list<string>
     */
    private function candidateNames(): array
    {
        return ['id_ed25519', 'id_ecdsa', 'id_rsa'];
    }
}
