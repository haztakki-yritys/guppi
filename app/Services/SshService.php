<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerCommandException;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

readonly class SshService
{
    private const string TUNNEL_OPEN = 'guppi-tunnel-open';

    public function __construct(
        public string $host,
        public string $user,
        private int $port,
        private ?string $knownHostsFile = null,
    ) {}

    public function asUser(string $user): self
    {
        return new self($this->host, $user, $this->port, $this->knownHostsFile);
    }

    /**
     * Kamal checks host keys against your own known_hosts, so a key left there by
     * an old server at the same address would stop it connecting to the new one.
     */
    public function forgetHostKey(): void
    {
        foreach (array_filter([$this->knownHostsFile, self::userKnownHostsFile()]) as $file) {
            if (is_file($file)) {
                Process::run(['ssh-keygen', '-R', $this->knownHostsName(), '-f', $file]);

                File::delete("{$file}.old");
            }
        }
    }

    public function trustHostKey(string $publicKey): void
    {
        if ($this->knownHostsFile === null) {
            return;
        }

        File::ensureDirectoryExists(dirname($this->knownHostsFile), 0700);

        File::append($this->knownHostsFile, "{$this->knownHostsName()} {$publicKey}\n");
    }

    /**
     * Kamal trusts any key it sees for a host missing from your own known_hosts,
     * and stops with a mismatch for a stale one, so it gets the project's.
     */
    public function shareHostKeyWithKamal(): void
    {
        if ($this->knownHostsFile === null || ! is_file($this->knownHostsFile)) {
            return;
        }

        $entries = $this->hostKeyEntries($this->knownHostsFile);

        $userFile = self::userKnownHostsFile();

        if ($entries === [] || $this->sameEntries($this->hostKeyEntries($userFile), $entries)) {
            return;
        }

        if (is_file($userFile)) {
            Process::run(['ssh-keygen', '-R', $this->knownHostsName(), '-f', $userFile]);

            File::delete("{$userFile}.old");
        }

        File::ensureDirectoryExists(dirname($userFile), 0700);

        File::append($userFile, implode("\n", $entries) . "\n");
    }

    /**
     * Asks the server for its key without checking it, so only use
     * this when there is no pinned key to check it against.
     */
    public function scanHostKey(): ?string
    {
        $result = Process::timeout($this->commandTimeoutInSeconds())->run([
            'ssh-keyscan',
            '-T',
            '10',
            '-t',
            'ed25519',
            '-p',
            (string) $this->port,
            $this->host,
        ]);

        foreach (explode("\n", $result->output()) as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];

            if (count($fields) >= 3 && $fields[1] === 'ssh-ed25519') {
                return "{$fields[1]} {$fields[2]}";
            }
        }

        return null;
    }

    public function hasCheckedHostKey(): bool
    {
        return $this->knownHostsFile !== null && $this->hostKeyEntries($this->knownHostsFile) !== [];
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    public function withPrivileges(array $command): array
    {
        return $this->user === 'root' ? $command : ['sudo', '--non-interactive', ...$command];
    }

    /**
     * @param  list<string>  $command
     */
    public function run(array $command): ProcessResult
    {
        return Process::timeout($this->commandTimeoutInSeconds())->run($this->sshCommand($command));
    }

    /**
     * @param  list<string>  $command
     */
    public function output(array $command): string
    {
        $result = $this->run($command);

        if ($result->failed()) {
            throw ServerCommandException::on($this->host, $command, (int) $result->exitCode(), $result->errorOutput());
        }

        return $result->output();
    }

    /**
     * @param  list<string>  $command
     * @param  Closure(string): void  $writeOutput
     */
    public function interactive(TerminalService $terminalService, array $command, Closure $writeOutput): int
    {
        return $terminalService->run(
            $this->sshCommand($command, allocateTerminal: $terminalService->isInteractiveTerminal()),
            $writeOutput,
        );
    }

    /**
     * @param  list<string>  $command
     * @param  Closure(string): void  $receiveOutput
     */
    public function stream(array $command, Closure $receiveOutput): int
    {
        return Process::forever()
            ->start($this->sshCommand($command), fn (string $type, string $output) => $receiveOutput($output))
            ->wait()
            ->exitCode();
    }

    /**
     * @param  Closure(string): void  $receiveOutput
     */
    public function runScript(string $script, Closure $receiveOutput): int
    {
        $path = '/var/tmp/guppi-' . bin2hex(random_bytes(8)) . '.sh';

        $this->upload($script, $path, '0700');

        // The script runs from a file rather than
        // stdin, so a package that reads stdin
        // cannot swallow the rest of it.
        return $this->stream($this->withPrivileges([
            'sh',
            '-c',
            'trap \'rm -f "$1"\' EXIT HUP INT TERM; bash "$1" < /dev/null',
            'run',
            $path,
        ]), $receiveOutput);
    }

    /**
     * @param  list<string>  $command
     */
    public function runWithoutTimeout(array $command): ProcessResult
    {
        return Process::forever()->run($this->sshCommand($command));
    }

    public function upload(string $contents, string $path, string $mode): void
    {
        $result = Process::timeout($this->commandTimeoutInSeconds())
            ->input($contents)
            ->run($this->sshCommand($this->withPrivileges([
                'sh',
                '-c',
                'umask 077 && mkdir -p "$(dirname "$1")" && cat > "$1.guppi" && chmod "$2" "$1.guppi" && mv "$1.guppi" "$1"',
                'upload',
                $path,
                $mode,
            ])));

        if ($result->failed()) {
            throw ServerCommandException::on(
                $this->host,
                ['upload', $path],
                (int) $result->exitCode(),
                $result->errorOutput(),
            );
        }
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    public function sshCommand(array $command, bool $allocateTerminal = false): array
    {
        return [
            'ssh',
            ...$this->connectionOptions($allocateTerminal),
            '-p',
            (string) $this->port,
            "{$this->user}@{$this->host}",
            '--',
            implode(' ', array_map(escapeshellarg(...), $command)),
        ];
    }

    /**
     * SSH runs the local command only once the forward is listening,
     * so its line on standard output says the tunnel is open.
     *
     * @param  Closure(): void  $whenOpen
     */
    public function tunnel(int $localPort, string $remoteHost, int $remotePort, Closure $whenOpen): ProcessResult
    {
        $isOpen = false;

        return Process::forever()
            ->start(
                $this->tunnelCommand($localPort, $remoteHost, $remotePort),
                function (string $type, string $output) use (&$isOpen, $whenOpen) {
                    if (! $isOpen && $type === 'out' && str_contains($output, self::TUNNEL_OPEN)) {
                        $isOpen = true;

                        $whenOpen();
                    }
                },
            )
            ->wait();
    }

    /**
     * @return list<string>
     */
    public function tunnelCommand(int $localPort, string $remoteHost, int $remotePort): array
    {
        return [
            'ssh',
            '-N',
            '-T',
            '-o',
            'BatchMode=yes',
            '-o',
            'ConnectTimeout=10',
            '-o',
            'ServerAliveInterval=15',
            '-o',
            'ServerAliveCountMax=4',
            ...$this->hostKeyOptions(),
            '-o',
            'ControlPath=none',
            '-o',
            'ExitOnForwardFailure=yes',
            '-o',
            'PermitLocalCommand=yes',
            '-o',
            'LocalCommand=echo ' . self::TUNNEL_OPEN,
            '-L',
            "127.0.0.1:{$localPort}:{$remoteHost}:{$remotePort}",
            '-p',
            (string) $this->port,
            "{$this->user}@{$this->host}",
        ];
    }

    /**
     * A connection shared with one made straight to the server would let
     * this pass without going through the proxy, so it never shares.
     *
     * @param  list<string>  $command
     * @return list<string>
     */
    public function commandThroughProxy(string $proxyCommand, array $command): array
    {
        return [
            'ssh',
            '-T',
            '-o',
            'ConnectTimeout=30',
            ...$this->hostKeyOptions(),
            '-o',
            'ControlMaster=no',
            '-o',
            'ControlPath=none',
            '-o',
            "ProxyCommand={$proxyCommand}",
            '-p',
            (string) $this->port,
            "{$this->user}@{$this->host}",
            '--',
            implode(' ', array_map(escapeshellarg(...), $command)),
        ];
    }

    private static function userKnownHostsFile(): string
    {
        return getenv('HOME') . '/.ssh/known_hosts';
    }

    /**
     * @param  list<string>  $these
     * @param  list<string>  $those
     */
    private function sameEntries(array $these, array $those): bool
    {
        sort($these);

        sort($those);

        return $these === $those;
    }

    /**
     * OpenSSH records a server on any port other than 22 as [host]:port.
     */
    private function knownHostsName(): string
    {
        return $this->port === 22 ? $this->host : "[{$this->host}]:{$this->port}";
    }

    /**
     * @return list<string>
     */
    private function hostKeyEntries(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }

        $output = Process::run(['ssh-keygen', '-F', $this->knownHostsName(), '-f', $file])->output();

        return array_values(array_filter(
            explode("\n", $output),
            fn (string $line) => trim($line) !== '' && ! str_starts_with($line, '#'),
        ));
    }

    /**
     * @return list<string>
     */
    private function connectionOptions(bool $allocateTerminal): array
    {
        return [
            $allocateTerminal ? '-t' : '-T',
            '-o',
            'BatchMode=' . ($allocateTerminal ? 'no' : 'yes'),
            '-o',
            'ConnectTimeout=10',
            '-o',
            'ServerAliveInterval=15',
            '-o',
            'ServerAliveCountMax=4',
            ...$this->hostKeyOptions(),
            '-o',
            'ControlMaster=auto',
            '-o',
            'ControlPersist=60',
            '-o',
            'ControlPath=' . $this->controlPath(),
        ];
    }

    /**
     * A known hosts file kept with the project pins each server's
     * key, so a fresh machine such as a GitHub runner checks it
     * against that key instead of trusting whatever it sees.
     *
     * @return list<string>
     */
    private function hostKeyOptions(): array
    {
        if ($this->knownHostsFile === null) {
            return ['-o', 'StrictHostKeyChecking=accept-new'];
        }

        $folder = dirname($this->knownHostsFile);

        if (! is_dir($folder) && is_dir(dirname($folder))) {
            mkdir($folder, 0755);
        }

        return [
            '-o',
            'StrictHostKeyChecking=' . ($this->isRunningInCi() ? 'yes' : 'accept-new'),
            '-o',
            'UserKnownHostsFile=' . $this->knownHostsFile,
        ];
    }

    /**
     * A CI runner has never met the server, so it only trusts the
     * key committed with the project and never learns a new one.
     */
    private function isRunningInCi(): bool
    {
        return filter_var(getenv('CI'), FILTER_VALIDATE_BOOL);
    }

    /**
     * Unix sockets are limited to about 104 characters on macOS,
     * and the system temp folder there is too long for one,
     * so the socket lives in the user's own .ssh folder.
     */
    private function controlPath(): string
    {
        $folder = getenv('HOME') . '/.ssh';

        if (! is_dir($folder)) {
            mkdir($folder, 0700, recursive: true);
        }

        return $folder . '/guppi-%C';
    }

    private function commandTimeoutInSeconds(): int
    {
        return 120;
    }
}
