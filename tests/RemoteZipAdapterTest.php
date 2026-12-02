<?php

declare(strict_types=1);

namespace ElGigi\FlysystemUsefulAdapters\Tests;

use Berlioz\Http\Message\HttpFactory;
use Closure;
use ElGigi\FlysystemUsefulAdapters\RemoteZipAdapter;
use ElGigi\FlysystemUsefulAdapters\RetryAdapter;
use InvalidArgumentException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use ZipArchive;

class RemoteZipAdapterTest extends TestCase
{
    private const URL = 'https://example.org/repository.zip';
    private string $directory;
    private HttpFactory $factory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/remote-zip-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->factory = new HttpFactory();
    }

    protected function tearDown(): void
    {
        rmdir($this->directory);
    }

    private function zip(array $files): string
    {
        $path = $this->directory . '/fixture.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $file) {
            if (str_ends_with($file, '/')) {
                $zip->addEmptyDir(rtrim($file, '/'));
            } else {
                $zip->addFromString($file, 'contents');
            }
        }
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    private function filesystem(string $bytes, int $status = 200, int $requests = 1, ...$options): Filesystem
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::exactly($requests))->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($status, $bytes) {
                self::assertSame(self::URL, (string)$request->getUri());
                self::assertSame('GET', $request->getMethod());
                self::assertSame('Bearer test', $request->getHeaderLine('Authorization'));

                return $this->factory->createResponse($status)->withBody($this->factory->createStream($bytes));
            }
        );

        return new Filesystem(new RemoteZipAdapter(
            self::URL, $client, $this->factory, ...array_merge([
                'temporaryDirectory' => $this->directory,
                'headers' => ['Authorization' => 'Bearer test'],
            ], $options)
        ));
    }

    public static function roots(): array
    {
        return [
            ['', false, 'snapshot/docs/page'],
            ['snapshot/docs', false, 'page'],
            ['', true, 'docs/page'],
            ['docs', true, 'page'],
        ];
    }

    /** @dataProvider roots */
    public function testReadsReuseTheTemporaryArchive(string $root, bool $stripRoot, string $path): void
    {
        $bytes = $this->zip(['snapshot/docs/page']);
        $fs = $this->filesystem($bytes, root: $root, stripRoot: $stripRoot, maxSize: strlen($bytes));
        self::assertSame([], glob($this->directory . '/*'));
        self::assertSame([$path], $fs->listContents('/', true)->map(fn ($entry) => $entry->path())->toArray());
        self::assertSame('contents', $fs->read($path));
        self::assertTrue($fs->fileExists($path));
        self::assertCount(1, glob($this->directory . '/*'));
        unset($fs);
        self::assertSame([], glob($this->directory . '/*'));
    }

    public static function mutations(): array
    {
        return [
            'write' => [static fn (Filesystem $fs) => $fs->write('new', 'content')],
            'writeStream' => [static fn (Filesystem $fs) => $fs->writeStream('new', fopen('php://memory', 'rb'))],
            'delete' => [static fn (Filesystem $fs) => $fs->delete('file')],
            'deleteDirectory' => [static fn (Filesystem $fs) => $fs->deleteDirectory('directory')],
            'createDirectory' => [static fn (Filesystem $fs) => $fs->createDirectory('directory')],
            'setVisibility' => [static fn (Filesystem $fs) => $fs->setVisibility('file', 'public')],
            'move' => [static fn (Filesystem $fs) => $fs->move('file', 'new')],
            'copy' => [static fn (Filesystem $fs) => $fs->copy('file', 'new')],
        ];
    }

    /** @dataProvider mutations */
    public function testMutationIsRefusedWithoutDownload(Closure $mutation): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('sendRequest');
        $fs = new Filesystem(new RemoteZipAdapter(self::URL, $client, $this->factory));
        $this->expectException(FilesystemException::class);
        $this->expectExceptionMessage('readonly adapter');
        $mutation($fs);
    }

    public function testNegativeMaxSizeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RemoteZipAdapter(self::URL, $this->createStub(ClientInterface::class), $this->factory, maxSize: -1);
    }

    public function testUnusableTemporaryDirectoryFailsWithoutDownload(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('sendRequest');
        $fs = new Filesystem(new RemoteZipAdapter(
            self::URL,
            $client,
            $this->factory,
            temporaryDirectory: $this->directory . '/missing'
        ));
        $this->expectException(UnableToReadFile::class);
        $this->expectExceptionMessage('Temporary directory is not writable');
        $fs->read('file');
    }

    public function testShallowListingWithExplicitDirectoryEntries(): void
    {
        $bytes = $this->zip(['snapshot/', 'snapshot/docs/', 'snapshot/docs/page']);
        $fs = $this->filesystem($bytes, stripRoot: true);
        self::assertTrue($fs->directoryExists('docs'));
        $entries = $fs->listContents('')->toArray();
        self::assertCount(1, $entries);
        self::assertTrue($entries[0]->isDir());
        self::assertSame('docs', $entries[0]->path());
        self::assertSame('contents', $fs->read('docs/page'));
    }

    public static function failures(): array
    {
        return [
            'HTTP error' => ['', 404, [], 'HTTP status 404', false],
            'redirect returned by client' => ['', 302, [], 'HTTP status 302', false],
            'invalid archive' => ['not a ZIP', 200, [], 'Invalid ZIP', true],
            'stream exceeds limit' => [str_repeat('a', 8193), 200, ['maxSize' => 8192], 'exceeds maxSize', true],
            'empty ZIP' => ["PK\x05\x06" . str_repeat("\0", 18), 200, ['stripRoot' => true], 'no top-level', true],
            'top-level file' => [['file'], 200, ['stripRoot' => true], 'single top-level', true],
            'multiple directories' => [['a/file', 'b/file'], 200, ['stripRoot' => true], 'single top-level', true],
            'mixed root' => [['a/file', 'file'], 200, ['stripRoot' => true], 'single top-level', true],
        ];
    }

    /** @dataProvider failures */
    public function testFailureCleansUpTemporaryFile(
        array|string $input,
        int $status,
        array $options,
        string $reason,
        bool $remembered
    ): void {
        $bytes = is_array($input) ? $this->zip($input) : $input;
        $fs = $this->filesystem($bytes, $status, $remembered ? 1 : 2, ...$options);
        try {
            $fs->fileExists('file');
            self::fail('Expected the operation to fail.');
        } catch (UnableToReadFile $exception) {
            self::assertStringContainsString($reason, $exception->getMessage());
        }
        self::assertSame([], glob($this->directory . '/*'));
        try {
            $fs->read('file');
            self::fail('Expected the operation to fail again.');
        } catch (UnableToReadFile $second) {
            self::assertSame($remembered, $second === $exception);
        }
        self::assertSame([], glob($this->directory . '/*'));
    }

    public function testRetryAdapterDownloadsAgainAfterTransportFailure(): void
    {
        $bytes = $this->zip(['file']);
        $calls = 0;
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(
            function () use (&$calls, $bytes) {
                if (++$calls === 1) {
                    throw new class ('Connection reset.') extends RuntimeException implements ClientExceptionInterface {
                    };
                }

                return $this->factory->createResponse()->withBody($this->factory->createStream($bytes));
            }
        );
        $fs = new Filesystem(new RetryAdapter(
            new RemoteZipAdapter(self::URL, $client, $this->factory, temporaryDirectory: $this->directory),
            0
        ));
        self::assertSame('contents', $fs->read('file'));
        self::assertCount(1, glob($this->directory . '/*'));
    }
}
