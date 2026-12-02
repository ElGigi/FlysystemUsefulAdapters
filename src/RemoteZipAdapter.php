<?php

declare(strict_types=1);

namespace ElGigi\FlysystemUsefulAdapters;

use ElGigi\FlysystemUsefulAdapters\RemoteZip\LazyZipAdapter;
use InvalidArgumentException;
use League\Flysystem\ReadOnly\ReadOnlyFilesystemAdapter;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

final class RemoteZipAdapter extends ReadOnlyFilesystemAdapter
{
    public function __construct(
        string $url,
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        string $root = '',
        bool $stripRoot = false,
        array $headers = [],
        ?int $maxSize = null,
        ?string $temporaryDirectory = null
    ) {
        if ($maxSize !== null && $maxSize < 0) {
            throw new InvalidArgumentException('maxSize must be non-negative.');
        }

        parent::__construct(new LazyZipAdapter(
            $url, $client, $requestFactory, $root, $stripRoot, $headers, $maxSize,
            $temporaryDirectory ?? sys_get_temp_dir()
        ));
    }
}
