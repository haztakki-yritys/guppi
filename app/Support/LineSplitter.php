<?php

declare(strict_types=1);

namespace App\Support;

class LineSplitter
{
    private string $unfinishedLine = '';

    /**
     * @return list<string>
     */
    public function push(string $chunk): array
    {
        $lines = explode("\n", $this->unfinishedLine . $chunk);

        $this->unfinishedLine = array_pop($lines);

        return $lines;
    }

    /**
     * @return list<string>
     */
    public function flush(): array
    {
        $remaining = $this->unfinishedLine;

        $this->unfinishedLine = '';

        return $remaining === '' ? [] : [$remaining];
    }
}
