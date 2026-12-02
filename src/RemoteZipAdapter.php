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

namespace ElGigi\FlysystemUsefulAdapters;

use ElGigi\FlysystemUsefulAdapters\RemoteZip\LazyZipAdapter;
use InvalidArgumentException;
use League\Flysystem\ReadOnly\ReadOnlyFilesystemAdapter;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

class RemoteZipAdapter extends ReadOnlyFilesystemAdapter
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
            $url,
            $client,
            $requestFactory,
            $root,
            $stripRoot,
            $headers,
            $maxSize,
            $temporaryDirectory ?? sys_get_temp_dir()
        ));
    }
}
