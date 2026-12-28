<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\View\Compilers\CompilerInterface;
use RuntimeException;

/** Windows does not allow competing rename operations on an open Blade cache file. */
final class WindowsViewCompiler implements CompilerInterface
{
    public function __construct(private readonly CompilerInterface $compiler) {}

    public function getCompiledPath($path): string
    {
        return $this->compiler->getCompiledPath($path);
    }

    public function isExpired($path): bool
    {
        return $this->compiler->isExpired($path);
    }

    public function compile($path): void
    {
        $target = $this->getCompiledPath($path);
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the compiled view directory.');
        }
        // Keep a stable lock file. Removing it could split queued workers across locks.
        $lock = fopen($target.'.lock', 'c');
        if (!$lock) {
            throw new RuntimeException('Cannot open the compiled view lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock the compiled view.');
            }
            clearstatcache(true, $target);
            if ($this->isExpired($path)) {
                $this->compiler->compile($path);
            }
        } finally {
            fclose($lock);
        }
    }
}
