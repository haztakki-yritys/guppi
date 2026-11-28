<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\App;

class ScriptService
{
    public function rcloneVersion(): string
    {
        return '1.76.0';
    }

    /**
     * @param  array<string, string>  $variables
     */
    public function script(string $name, array $variables = []): string
    {
        return "#!/usr/bin/env bash\n" . $this->assignments($variables) . $this->contents("{$name}.sh");
    }

    public function file(string $name): string
    {
        return $this->contents($name);
    }

    /**
     * @param  array<string, string>  $placeholders
     */
    public function template(string $name, array $placeholders): string
    {
        $replacements = [];

        foreach ($placeholders as $placeholder => $value) {
            $replacements["{{{$placeholder}}}"] = $value;
        }

        return strtr($this->contents($name), $replacements);
    }

    /**
     * @param  array<string, string>  $variables
     */
    public function environmentFile(array $variables): string
    {
        return $this->assignments($variables);
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function assignments(array $variables): string
    {
        $lines = '';

        foreach ($variables as $name => $value) {
            $lines .= $name . '=' . escapeshellarg($value) . "\n";
        }

        return $lines;
    }

    private function contents(string $name): string
    {
        return (string) file_get_contents(App::basePath("resources/server/{$name}"));
    }
}
