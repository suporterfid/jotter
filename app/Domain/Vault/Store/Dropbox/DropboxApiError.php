<?php

namespace App\Domain\Vault\Store\Dropbox;

use RuntimeException;

/**
 * An endpoint-specific Dropbox error (HTTP 409): `error_summary` such as
 * `path/conflict/file/..` or `path_lookup/not_found/..`. Never carries a token.
 */
final class DropboxApiError extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $error  the decoded `error` union
     */
    public function __construct(
        public readonly string $summary,
        public readonly array $error = [],
        public readonly int $status = 409,
    ) {
        parent::__construct('Dropbox: '.mb_substr($summary, 0, 200));
    }

    /** True when `error_summary` starts with $prefix, e.g. `path/conflict`. */
    public function is(string $prefix): bool
    {
        return str_starts_with($this->summary, $prefix);
    }

    public function notFound(): bool
    {
        return (bool) preg_match('#(^|/)not_found(/|$)#', $this->summary);
    }

    public function conflict(): bool
    {
        return (bool) preg_match('#(^|/)conflict(/|$)#', $this->summary);
    }
}
