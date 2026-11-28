<?php

declare(strict_types=1);

namespace App\Data;

use Illuminate\Support\Str;

readonly class ServerHealth
{
    public function __construct(
        public int $diskUsedPercentage,
        public int $diskFreeKilobytes,
        public int $memoryUsedPercentage,
        public float $loadAverage,
    ) {}

    /**
     * @return list<string>
     */
    public static function command(): array
    {
        return ['sh', '-c', 'df -Pk / | tail -n 1; free -k | grep Mem:; cat /proc/loadavg'];
    }

    public static function fromOutput(string $output): self
    {
        [$diskLine, $memoryLine, $loadLine] = array_pad(explode("\n", trim($output)), 3, '');

        $disk = preg_split('/\s+/', trim($diskLine));
        $memory = preg_split('/\s+/', trim($memoryLine));

        $memoryTotal = (int) ($memory[1] ?? 0);
        $memoryAvailable = (int) ($memory[6] ?? 0);

        return new self(
            diskUsedPercentage: (int) Str::before($disk[4] ?? '0', '%'),
            diskFreeKilobytes: (int) ($disk[3] ?? 0),
            memoryUsedPercentage: $memoryTotal > 0
                ? (int) round((($memoryTotal - $memoryAvailable) / $memoryTotal) * 100)
                : 0,
            loadAverage: (float) Str::before($loadLine, ' '),
        );
    }

    public function diskFreeForHumans(): string
    {
        return round(($this->diskFreeKilobytes / 1024) / 1024, 1) . ' GB';
    }
}
