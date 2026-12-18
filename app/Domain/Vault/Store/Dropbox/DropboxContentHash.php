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
