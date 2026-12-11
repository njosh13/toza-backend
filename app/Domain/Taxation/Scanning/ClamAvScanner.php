<?php

declare(strict_types=1);

namespace App\Domain\Taxation\Scanning;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * ClamAV over clamd's INSTREAM command. `address` is a socket (tcp://clamav:3310 or unix:///var/run/clamav/clamd.ctl).
 * Fails closed: when it is switched on and clamd cannot be reached, the upload is refused with 503, never let through.
 */
final class ClamAvScanner implements VoucherScanner
{
    public function __construct(private readonly string $address, private readonly int $timeout = 10) {}

    public function isClean(string $absolutePath): bool
    {
        $socket = @stream_socket_client($this->address, $errno, $error, $this->timeout);
        $handle = @fopen($absolutePath, 'rb');

        if ($socket === false || $handle === false) {
            throw new HttpException(503, 'Files cannot be scanned right now. Try again shortly.');
        }

        try {
            stream_set_timeout($socket, $this->timeout);
            fwrite($socket, "zINSTREAM\0");

            while (! feof($handle)) {
                $chunk = fread($handle, 8192);

                if ($chunk === false) {
                    throw new HttpException(503, 'Files cannot be scanned right now. Try again shortly.');
                }

                if ($chunk !== '') {
                    fwrite($socket, pack('N', strlen($chunk)).$chunk);
                }
            }

            fwrite($socket, pack('N', 0));
            $reply = trim((string) stream_get_contents($socket), "\0 \n");
        } finally {
            fclose($handle);
            fclose($socket);
        }

        if (str_ends_with($reply, 'OK')) {
            return true;
        }

        if (str_ends_with($reply, 'FOUND')) {
            return false;
        }

        throw new HttpException(503, 'Files cannot be scanned right now. Try again shortly.');
    }
}