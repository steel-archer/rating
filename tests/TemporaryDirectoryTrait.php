<?php

declare(strict_types=1);

namespace App\Tests;

use Random\RandomException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A fresh directory in the system temp dir for tests that need real files.
 */
trait TemporaryDirectoryTrait
{
    private ?string $temporaryDirectory = null;

    /**
     * @throws RandomException
     */
    private function createTemporaryDirectory(): string
    {
        $this->temporaryDirectory = sys_get_temp_dir() . '/rating-test-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->temporaryDirectory);

        return $this->temporaryDirectory;
    }

    private function removeTemporaryDirectory(): void
    {
        if ($this->temporaryDirectory !== null) {
            new Filesystem()->remove($this->temporaryDirectory);
            $this->temporaryDirectory = null;
        }
    }

    /**
     * @param array<string, string> $files file name => content
     */
    private function writeFiles(string $directory, array $files): void
    {
        foreach ($files as $name => $content) {
            file_put_contents($directory . '/' . $name, $content);
        }
    }
}
