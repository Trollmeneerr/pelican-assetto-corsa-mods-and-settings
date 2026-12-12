<?php

namespace AcManager\Support;

/**
 * Writes a zip while the files are being read, so nothing is built or stored first.
 *
 * Files are stored as they are (no compression): the exact size of the zip is known before the first byte,
 * so downloads show real progress, and the panel spends no CPU on it. The CRC of each file is worked out
 * while it streams and written after it (data descriptor). ZIP64 records are used for files or zips of 4 GB
 * and more.
 */
final class ZipStream
{
    private const MAX32 = 0xFFFFFFFF;

    private const MAX16 = 0xFFFF;

    /** UTF-8 names + sizes/CRC in a data descriptor after the data. */
    private const FLAGS = 0x0808;

    /** 2020-01-01 00:00 in DOS format: a fixed time keeps the zip byte-for-byte the same each download. */
    private const DOS_TIME = 0;

    private const DOS_DATE = (2020 - 1980) << 9 | 1 << 5 | 1;

    /** @var list<array{name:string,size:int,source:mixed,offset:int,z64:bool,crc:int}> */
    private array $entries = [];

    private int $length = 0;

    /**
     * @param  list<array{name:string,size:int,source:mixed}>  $files  name inside the zip, exact byte size, and
     *                                                                  anything the opener passed to stream() understands
     */
    public function __construct(array $files)
    {
        $offset = 0;
        foreach ($files as $f) {
            $name = (string) $f['name'];
            $size = (int) $f['size'];
            $z64 = $size >= self::MAX32;
            $this->entries[] = ['name' => $name, 'size' => $size, 'source' => $f['source'] ?? null, 'offset' => $offset, 'z64' => $z64, 'crc' => 0];
            $offset += 30 + strlen($name) + ($z64 ? 20 : 0) + $size + ($z64 ? 24 : 16);
        }
        $cdOffset = $offset;
        $cdSize = 0;
        foreach ($this->entries as $e) {
            $cdSize += 46 + strlen($e['name']) + self::centralExtraLength($e);
        }
        $this->length = $cdOffset + $cdSize + (self::needsZip64End(count($this->entries), $cdOffset, $cdSize) ? 56 + 20 : 0) + 22;
    }

    /** Exact size of the zip in bytes. */
    public function length(): int
    {
        return $this->length;
    }

    /**
     * Writes the zip.
     *
     * @param  callable(mixed):\Psr\Http\Message\StreamInterface  $open  gives a readable stream for an entry's source
     * @param  callable(string):bool  $write  sends bytes on; returns false to stop (client went away)
     */
    public function stream(callable $open, callable $write): void
    {
        $written = 0;
        $out = function (string $bytes) use ($write, &$written) {
            if ($bytes === '') {
                return;
            }
            if ($write($bytes) === false) {
                throw new ZipStreamAborted;
            }
            $written += strlen($bytes);
        };

        try {
            foreach ($this->entries as $i => $e) {
                if ($written !== $e['offset']) {
                    throw new \LogicException('Zip layout out of step.');
                }
                $out(self::localHeader($e));
                $crc = hash_init('crc32b');
                $left = $e['size'];
                if ($left > 0) {
                    $body = $open($e['source']);
                    while ($left > 0 && ! $body->eof()) {
                        $chunk = $body->read(min(1024 * 1024, $left));
                        if ($chunk === '') {
                            continue;
                        }
                        hash_update($crc, $chunk);
                        $left -= strlen($chunk);
                        $out($chunk);
                    }
                    $body->close();
                }
                if ($left !== 0) {
                    // The file changed size since it was listed: the zip would be broken, so stop here.
                    throw new \RuntimeException('File "' . $e['name'] . '" changed while it was being sent.');
                }
                $this->entries[$i]['crc'] = $e['crc'] = (int) hexdec(hash_final($crc));
                $out(self::descriptor($e));
            }
            $cdOffset = $written;
            foreach ($this->entries as $e) {
                $out(self::centralHeader($e));
            }
            $out(self::end(count($this->entries), $cdOffset, $written - $cdOffset));
        } catch (ZipStreamAborted) {
            return;
        }
    }

    private static function version(array $e): int
    {
        return $e['z64'] || $e['offset'] >= self::MAX32 ? 45 : 20;
    }

    private static function localHeader(array $e): string
    {
        $extra = $e['z64'] ? pack('vvPP', 0x0001, 16, $e['size'], $e['size']) : '';
        $size32 = $e['z64'] ? self::MAX32 : $e['size'];

        return pack('VvvvvvVVVvv', 0x04034b50, self::version($e), self::FLAGS, 0, self::DOS_TIME, self::DOS_DATE, 0, $size32, $size32, strlen($e['name']), strlen($extra))
            . $e['name'] . $extra;
    }

    private static function descriptor(array $e): string
    {
        return $e['z64']
            ? pack('VVPP', 0x08074b50, $e['crc'], $e['size'], $e['size'])
            : pack('VVVV', 0x08074b50, $e['crc'], $e['size'], $e['size']);
    }

    private static function centralExtraLength(array $e): int
    {
        $n = ($e['z64'] ? 16 : 0) + ($e['offset'] >= self::MAX32 ? 8 : 0);

        return $n === 0 ? 0 : 4 + $n;
    }

    private static function centralHeader(array $e): string
    {
        $fields = '';
        if ($e['z64']) {
            $fields .= pack('PP', $e['size'], $e['size']);
        }
        if ($e['offset'] >= self::MAX32) {
            $fields .= pack('P', $e['offset']);
        }
        $extra = $fields === '' ? '' : pack('vv', 0x0001, strlen($fields)) . $fields;
        $size32 = $e['z64'] ? self::MAX32 : $e['size'];
        $version = self::version($e);

        return pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            3 << 8 | $version,         // made by: Unix
            $version,
            self::FLAGS,
            0,                         // stored
            self::DOS_TIME,
            self::DOS_DATE,
            $e['crc'],
            $size32,
            $size32,
            strlen($e['name']),
            strlen($extra),
            0, 0, 0,                   // comment, disk, internal attributes
            0100644 << 16,             // rw-r--r-- file
            min($e['offset'], self::MAX32)
        ) . $e['name'] . $extra;
    }

    private static function needsZip64End(int $count, int $cdOffset, int $cdSize): bool
    {
        return $count >= self::MAX16 || $cdOffset >= self::MAX32 || $cdSize >= self::MAX32;
    }

    private static function end(int $count, int $cdOffset, int $cdSize): string
    {
        $out = '';
        if (self::needsZip64End($count, $cdOffset, $cdSize)) {
            $z64At = $cdOffset + $cdSize;
            $out .= pack('VPvvVVPPPP', 0x06064b50, 44, 3 << 8 | 45, 45, 0, 0, $count, $count, $cdSize, $cdOffset);
            $out .= pack('VVPV', 0x07064b50, 0, $z64At, 1);
        }

        return $out . pack('VvvvvVVv', 0x06054b50, 0, 0, min($count, self::MAX16), min($count, self::MAX16), min($cdSize, self::MAX32), min($cdOffset, self::MAX32), 0);
    }
}

/** @internal the client stopped the download */
final class ZipStreamAborted extends \Exception {}
