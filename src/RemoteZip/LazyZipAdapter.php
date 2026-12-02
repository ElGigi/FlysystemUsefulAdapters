<?php

declare(strict_types=1);

namespace ElGigi\FlysystemUsefulAdapters\RemoteZip;

use Closure;
use ElGigi\FlysystemUsefulAdapters\CallableAdapter;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\ZipArchive\ZipArchiveAdapter;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Throwable;
use ZipArchive;

/** @internal Read operations reach this adapter through the read-only decorator. */
final class LazyZipAdapter extends CallableAdapter
{
    private ?ZipArchiveAdapter $archive = null;

    public function __construct(
        private string $url,
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private string $root,
        private bool $stripRoot,
        private array $headers,
        private ?int $maxSize,
        private string $temporaryDirectory
    ) {
    }

    protected function callAdapter(string $method, array $args, ?Closure $callback = null): mixed
    {
        $this->archive ??= $this->loadArchive();

        return $this->archive->{$method}(...array_values($args));
    }

    private function loadArchive(): ZipArchiveAdapter
    {
        $provider = new TemporaryZipProvider($this->temporaryDirectory);
        $file = $provider->openForDownload();
        try {
            $this->download($file);
        } catch (UnableToReadFile $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw UnableToReadFile::fromLocation('remote ZIP', 'Download failed.', $exception);
        } finally {
            fclose($file);
        }

        $zip = $provider->createZipArchive();
        try {
            $root = $this->stripRoot ? $this->singleDirectory($zip) . '/' . ltrim($this->root, '/') : $this->root;
        } finally {
            $zip->close();
        }

        return new ZipArchiveAdapter($provider, $root);
    }

    private function download($file): void
    {
        $request = $this->requestFactory->createRequest('GET', $this->url);
        foreach ($this->headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $this->client->sendRequest($request);
        $body = $response->getBody();
        try {
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw UnableToReadFile::fromLocation('remote ZIP', "HTTP status $status.");
            }

            if ($body->isSeekable()) {
                $body->rewind();
            }
            $size = 0;
            while (!$body->eof()) {
                $chunk = $body->read(8192);
                $length = strlen($chunk);
                $size += $length;
                if ($this->maxSize !== null && $size > $this->maxSize) {
                    throw UnableToReadFile::fromLocation('remote ZIP', 'Archive exceeds maxSize.');
                }
                if (($length === 0 && !$body->eof()) || fwrite($file, $chunk) !== $length) {
                    throw UnableToReadFile::fromLocation('remote ZIP', 'Incomplete transfer to temporary file.');
                }
            }
        } finally {
            $body->close();
        }
    }

    private function singleDirectory(ZipArchive $zip): string
    {
        $directory = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $parts = explode('/', (string)$zip->getNameIndex($i), 2);
            if (count($parts) !== 2 || $parts[0] === '' || ($directory !== null && $directory !== $parts[0])) {
                throw UnableToReadFile::fromLocation('remote ZIP', 'Expected a single top-level directory.');
            }
            $directory = $parts[0];
        }

        return $directory ?? throw UnableToReadFile::fromLocation('remote ZIP', 'Archive has no top-level directory.');
    }
}
