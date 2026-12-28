<?php
declare(strict_types=1);

namespace Mage\Files;

use Illuminate\Support\Collection;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;

/**
 * Files in one of the folders of the shop: Mage::files('media')->put('my/a.txt', 'text')
 *
 * It works with S3 too when the shop keeps its media there. A path cannot leave the folder.
 */
class Files
{
    private readonly WriteInterface $folder;

    /**
     * @param string $folder media, var, log, tmp, pub or another code of Magento's DirectoryList
     */
    public function __construct(private readonly string $code = 'var')
    {
        $this->folder = \Mage::get(Filesystem::class)->getDirectoryWrite($code);
    }

    public function get(string $path): string
    {
        return $this->folder->readFile($path);
    }

    public function put(string $path, string $content): void
    {
        $this->folder->writeFile($path, $content);
    }

    public function append(string $path, string $content): void
    {
        $this->folder->writeFile($path, $content, 'a+');
    }

    public function exists(string $path): bool
    {
        return $this->folder->isExist($path);
    }

    public function size(string $path): int
    {
        return (int)$this->folder->stat($path)['size'];
    }

    /**
     * A file or a folder with everything inside; false when there is none
     */
    public function delete(string $path): bool
    {
        if (trim($path, './') === '') {
            throw new \InvalidArgumentException('This would delete the whole folder');
        }

        return $this->folder->isExist($path) && $this->folder->delete($path);
    }

    public function copy(string $from, string $to): void
    {
        $this->folder->copyFile($from, $to);
    }

    public function move(string $from, string $to): void
    {
        $this->folder->renameFile($from, $to);
    }

    /**
     * Files of a folder, with $deep also of the folders inside
     *
     * @return Collection<int, string>
     */
    public function list(string $path = '', bool $deep = false): Collection
    {
        if (!$this->folder->isExist($path ?: null)) {
            return new Collection();
        }

        return (new Collection($deep ? $this->folder->readRecursively($path ?: null) : $this->folder->read($path ?: null)))
            ->filter(fn (string $file) => $this->folder->isFile($file))->sort()->values();
    }

    /**
     * Full path on the disk
     */
    public function path(string $path = ''): string
    {
        return $this->folder->getAbsolutePath($path);
    }

    /**
     * Address for the browser, only for files of the folder media
     */
    public function url(string $path): string
    {
        if ($this->code !== 'media') {
            throw new \LogicException('Only the files of the folder media have an address');
        }

        return \Mage::getMediaURL() . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }
}
