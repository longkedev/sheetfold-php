<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * Stream wrapper that exposes a zip entry (opened through ZipArchive::getStream) as a normal
 * URI. XMLReader can then pull-parse an entry straight out of the archive without extracting
 * it to disk and without loading it into memory. This also works for paths containing '#',
 * spaces or non-ASCII bytes, which the built-in zip:// wrapper cannot handle reliably.
 */
final class ZipStream
{
    public const SCHEME = 'sheetfoldzip';

    /** @var array<int, resource> */
    private static array $handles = [];
    private static int $seq = 0;
    private static bool $registered = false;

    /** @var resource|null set by PHP when the wrapper is opened with a context */
    public $context;

    /** @var resource|null */
    private $fp = null;

    public static function register(): void
    {
        if (!self::$registered) {
            stream_wrapper_register(self::SCHEME, self::class);
            self::$registered = true;
        }
    }

    /**
     * Hand a zip entry stream to the wrapper and return its URI.
     * @param resource $fp
     */
    public static function uri($fp): string
    {
        self::register();
        $id = ++self::$seq;
        self::$handles[$id] = $fp;
        return self::SCHEME . '://' . $id;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $id = (int) substr($path, strlen(self::SCHEME . '://'));
        if (!isset(self::$handles[$id])) {
            return false;
        }
        $this->fp = self::$handles[$id];
        unset(self::$handles[$id]);
        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->fp === null) {
            return '';
        }
        $data = fread($this->fp, max(1, $count));
        return $data === false ? '' : $data;
    }

    public function stream_eof(): bool
    {
        return $this->fp === null || feof($this->fp);
    }

    public function stream_close(): void
    {
        if ($this->fp !== null) {
            fclose($this->fp);
            $this->fp = null;
        }
    }

    /** @return array<int|string, int>|false */
    public function stream_stat()
    {
        return [];
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags)
    {
        return ['size' => 0, 'mode' => 0100644];
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return false;
    }

    public function stream_tell(): int
    {
        return 0;
    }
}
