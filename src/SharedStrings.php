<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * Shared-string table: index -> string, with a hard memory budget. Once the budget is hit the
 * already-seen strings move to a temp blob file and the table keeps only a packed 12-byte
 * offset/length record per entry (J: 8-byte offset, L: 4-byte length). Lookups then read the
 * blob through a tiny LRU cache, so high-cardinality columns no longer mean OOM.
 */
final class SharedStrings
{
    /** @var list<string> */
    private array $strings = [];
    private int $bytes = 0;
    private int $count = 0;
    private bool $spilled = false;

    /** @var resource|null */
    private $writeFh = null;
    /** @var resource|null */
    private $readFh = null;
    private string $meta = '';
    private ?string $blobPath = null;

    /** @var array<int, string> */
    private array $cache = [];
    private int $cacheBytes = 0;
    private const CACHE_LIMIT = 2048;

    public function __construct(
        private int $limitStrings = 300000,
        private int $limitBytes = 50331648,
    ) {
    }

    public function add(string $value): void
    {
        if ($this->spilled) {
            $this->appendSpilled($value);
            return;
        }
        $this->strings[] = $value;
        $this->bytes += strlen($value);
        $this->count++;
        if ($this->count > $this->limitStrings || $this->bytes > $this->limitBytes) {
            $this->spill();
        }
    }

    public function get(int $index): ?string
    {
        if (!$this->spilled) {
            return $this->strings[$index] ?? null;
        }
        if ($index < 0 || $index >= $this->count) {
            return null;
        }
        if (isset($this->cache[$index])) {
            return $this->cache[$index];
        }
        $packed = substr($this->meta, $index * 12, 12);
        if (strlen($packed) < 12) {
            return null;
        }
        $h = unpack('Joffset/Llen', $packed);
        fseek($this->readFh, $h['offset']);
        $data = $h['len'] > 0 ? (string) fread($this->readFh, $h['len']) : '';
        $this->remember($index, $data);
        return $data;
    }

    public function count(): int
    {
        return $this->count;
    }

    public function spilled(): bool
    {
        return $this->spilled;
    }

    public function cleanup(): void
    {
        if ($this->writeFh !== null) {
            fclose($this->writeFh);
            $this->writeFh = null;
        }
        if ($this->readFh !== null) {
            fclose($this->readFh);
            $this->readFh = null;
        }
        if ($this->blobPath !== null) {
            @unlink($this->blobPath);
            $this->blobPath = null;
        }
        $this->strings = [];
        $this->cache = [];
    }

    private function spill(): void
    {
        $this->blobPath = tempnam(sys_get_temp_dir(), 'sheetfold-sst-');
        if ($this->blobPath === false) {
            throw new SheetfoldException('cannot create a temp file for the shared-string table');
        }
        $this->writeFh = fopen($this->blobPath, 'w+b');
        $this->readFh = fopen($this->blobPath, 'rb');
        if ($this->writeFh === false || $this->readFh === false) {
            throw new SheetfoldException('cannot open the shared-string temp file');
        }
        $meta = '';
        foreach ($this->strings as $s) {
            $meta .= pack('JL', ftell($this->writeFh), strlen($s));
            fwrite($this->writeFh, $s);
        }
        $this->meta = $meta;
        $this->strings = [];
        $this->bytes = 0;
        $this->spilled = true;
    }

    private function appendSpilled(string $value): void
    {
        $len = strlen($value);
        fseek($this->writeFh, 0, SEEK_END);
        $this->meta .= pack('JL', ftell($this->writeFh), $len);
        fwrite($this->writeFh, $value);
        $this->count++;
    }

    private function remember(int $index, string $value): void
    {
        if ($this->cacheBytes > 8 << 20) {
            $this->cache = [];
            $this->cacheBytes = 0;
        }
        $this->cache[$index] = $value;
        $this->cacheBytes += strlen($value);
    }
}
