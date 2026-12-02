<?php
/*
 * @license   https://opensource.org/licenses/MIT MIT License
 * @copyright 2026 Ronan GIRON
 * @author    Ronan GIRON <https://github.com/ElGigi>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, to the root.
 */

declare(strict_types=1);

namespace ElGigi\FlysystemUsefulAdapters\RemoteZip;

use League\Flysystem\UnableToReadFile;
use League\Flysystem\ZipArchive\ZipArchiveProvider;
use ZipArchive;

/** @internal Owns the downloaded file for the lifetime of the ZIP reader. */
final class TemporaryZipProvider implements ZipArchiveProvider
{
    private string $path;

    public function __construct(string $directory)
    {
        $directory = realpath($directory);
        if ($directory === false || !is_dir($directory) || !is_writable($directory)) {
            throw UnableToReadFile::fromLocation('remote ZIP', 'Temporary directory is not writable.');
        }

        $path = @tempnam($directory, 'remote-zip-');
        if ($path === false) {
            throw UnableToReadFile::fromLocation('remote ZIP', 'Could not create temporary file.');
        }
        $this->path = $path;
        if (dirname($path) !== $directory) {
            unlink($path);
            throw UnableToReadFile::fromLocation('remote ZIP', 'Could not use requested temporary directory.');
        }
    }

    public function __destruct()
    {
        @unlink($this->path);
    }

    public function openForDownload()
    {
        $file = @fopen($this->path, 'wb');
        if ($file === false) {
            throw UnableToReadFile::fromLocation($this->path, 'Could not open temporary file for writing.');
        }

        return $file;
    }

    public function createZipArchive(): ZipArchive
    {
        $zip = new ZipArchive();
        if ($zip->open($this->path, ZipArchive::RDONLY) !== true) {
            throw UnableToReadFile::fromLocation($this->path, 'Invalid ZIP archive.');
        }

        return $zip;
    }
}
