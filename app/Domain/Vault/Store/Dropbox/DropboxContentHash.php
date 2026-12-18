<?php

namespace App\Domain\Vault\Store\Dropbox;

/**
 * Dropbox's `content_hash` (plan §5.3): SHA-256 of the concatenated SHA-256
 * digests of each 4 MiB block. Lets a move check a file without downloading
 * it again (D-V5 confirms it against the real API).
 */
final class DropboxContentHash
{
    public const BLOCK = 4 * 1024 * 1024;

    private string $digests = '';

    private string $pending = '';

    /** Incremental: feed chunks of any size, in order. */
    public function update(string $chunk): void
    {
        $this->pending .= $chunk;
        while (strlen($this->pending) >= self::BLOCK) {
            $this->digests .= hash('sha256', substr($this->pending, 0, self::BLOCK), true);
            $this->pending = substr($this->pending, self::BLOCK);
        }
    }

    public function final(): string
    {
        $digests = $this->digests.($this->pending !== '' ? hash('sha256', $this->pending, true) : '');

        return hash('sha256', $digests);
    }

    public static function of(string $contents): string
    {
        $digests = '';
        $length = strlen($contents);
        for ($offset = 0; $offset < $length; $offset += self::BLOCK) {
            $digests .= hash('sha256', substr($contents, $offset, self::BLOCK), true);
        }

        return hash('sha256', $digests);
    }
}
