<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Data\DatabaseAccessory;
use App\Exceptions\DatabaseTunnelException;
use App\Services\DatabaseAccessoryService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Str;

use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\table;

#[Signature('db:tunnel {accessory? : The database accessory, the backups one when left out} {--port= : The port on this machine, a free one when left out} {--force : Skip the confirmation for protected environments}')]
#[Description('Open an SSH tunnel to an environment’s database, for a client such as TablePlus.')]
class DbTunnelCommand extends EnvironmentCommand
{
    public function handle(DatabaseAccessoryService $databaseAccessoryService): int
    {
        $this->ensureEnvironmentChangeIsConfirmed('open a tunnel to its database');

        $port = $this->localPort();

        $database = $databaseAccessoryService->find($this->environment(), $this->argument('accessory'));

        $isOpen = false;

        $result = $database->server->tunnel(
            $port,
            $database->address,
            $database->engine->port(),
            function () use (&$isOpen, $database, $port) {
                $isOpen = true;

                $this->describe($database, $port);
            },
        );

        if ($result->failed()) {
            $reason = trim($result->errorOutput());

            throw $isOpen ? DatabaseTunnelException::closed($reason) : DatabaseTunnelException::failed($reason);
        }

        return self::SUCCESS;
    }

    private function describe(DatabaseAccessory $database, int $port): void
    {
        info("Opened a tunnel to the {$database->engine->label()} database of “{$this->environment()->name}”.");

        table(['Setting', 'Value'], array_values(array_filter([
            ['Host', '127.0.0.1'],
            ['Port', (string) $port],
            ['User', $database->user],
            $database->database === null ? null : ['Database', $database->database],
        ])));

        note("{$this->passwordHint($database)} Press Ctrl+C to close the tunnel.");
    }

    private function passwordHint(DatabaseAccessory $database): string
    {
        return match (true) {
            $database->passwordSecret === null => "The password is the container’s {$database->passwordVariable} variable, which Kamal sets from the accessory’s env.",
            $database->secretsFile === null => "The password is Kamal’s {$database->passwordSecret} secret.",
            default => "The password is Kamal’s {$database->passwordSecret} secret, set in {$database->secretsFile}.",
        };
    }

    private function localPort(): int
    {
        $port = $this->option('port');

        if ($port === null) {
            return $this->freePort();
        }

        if (preg_match('/^[1-9][0-9]{0,4}$/D', (string) $port) !== 1 || (int) $port > 65535) {
            throw DatabaseTunnelException::invalidPort((string) $port);
        }

        return (int) $port;
    }

    private function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            throw DatabaseTunnelException::noFreePort();
        }

        $address = (string) stream_socket_get_name($socket, false);

        fclose($socket);

        return (int) Str::afterLast($address, ':');
    }
}
