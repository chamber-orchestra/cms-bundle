<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Support;

use ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyInterface;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\VersionAwareStorageInterface;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Decorates the real storage; remove() fails while the marker file exists, so a failure survives a process boundary.
 */
final class MarkerFailingStorage implements StorageInterface, VersionAwareStorageInterface
{
    public function __construct(private readonly StorageInterface $inner, private readonly string $marker)
    {
    }

    public function upload(File $file, NamingStrategyInterface $namingStrategy, string $prefix = ''): string
    {
        return $this->inner->upload($file, $namingStrategy, $prefix);
    }

    public function remove(string $resolvedPath): bool
    {
        if (\is_file($this->marker)) {
            throw new \RuntimeException('storage down');
        }

        return $this->inner->remove($resolvedPath);
    }

    public function resolvePath(string $path): string
    {
        return $this->inner->resolvePath($path);
    }

    public function resolveRelativePath(string $path, string $prefix = ''): string
    {
        return $this->inner->resolveRelativePath($path, $prefix);
    }

    public function resolveUri(string $path): ?string
    {
        return $this->inner->resolveUri($path);
    }

    public function download(string $relativePath, string $targetPath): void
    {
        $this->inner->download($relativePath, $targetPath);
    }

    public function version(string $resolvedPath): string
    {
        \assert($this->inner instanceof VersionAwareStorageInterface);

        return $this->inner->version($resolvedPath);
    }

    public function removeIfVersion(string $resolvedPath, string $version): bool
    {
        \assert($this->inner instanceof VersionAwareStorageInterface);
        if (\is_file($this->marker)) {
            throw new \RuntimeException('storage down');
        }

        return $this->inner->removeIfVersion($resolvedPath, $version);
    }

    public function downloadIfVersion(string $relativePath, string $targetPath, string $version): void
    {
        \assert($this->inner instanceof VersionAwareStorageInterface);
        $this->inner->downloadIfVersion($relativePath, $targetPath, $version);
    }
}
