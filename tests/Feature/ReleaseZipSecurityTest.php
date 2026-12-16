<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use ZipArchive;

#[Group('release')]
class ReleaseZipSecurityTest extends TestCase
{
    public function test_release_zip_contains_no_secrets_or_private_keys(): void
    {
        $configuredPath = getenv('JOTTER_RELEASE_ZIP');
        $path = $configuredPath ?: $this->newestReleaseZip();

        if (! is_file($path)) {
            if (is_string($configuredPath) && $configuredPath !== '') {
                $this->fail("Configured release zip does not exist: {$configuredPath}");
            }

            $this->markTestSkipped('Set JOTTER_RELEASE_ZIP to inspect a built release artifact.');
        }

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path), "Unable to open release zip: {$path}");

        $violations = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($index));

            if ($this->isForbiddenPath($name)) {
                $violations[] = "forbidden path: {$name}";
                continue;
            }

            if (str_starts_with($name, 'app/vendor/') || str_starts_with($name, 'app/lang/')) {
                continue;
            }

            $contents = $zip->getFromIndex($index);
            if (! is_string($contents) || str_contains($contents, "\0")) {
                continue;
            }

            if (preg_match('/-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----/', $contents) === 1) {
                $violations[] = "private key material: {$name}";
            }

            foreach (preg_split('/\R/', $contents) ?: [] as $lineNumber => $line) {
                if ($this->containsCredentialLiteral($line)) {
                    $violations[] = sprintf('credential-like literal: %s:%d', $name, $lineNumber + 1);
                }
            }
        }

        // The front-controller config routes /.well-known/oauth-* and /oauth/*
        // to Laravel; a release without it breaks MCP discovery (guide §3.1, #500).
        foreach (['app/public/.htaccess', 'app/public/index.php'] as $required) {
            if ($zip->locateName($required) === false) {
                $violations[] = "missing required file: {$required}";
            }
        }

        $zip->close();

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    /**
     * `jt release` writes dist/jotter-release-<version>.zip; pick the newest.
     */
    private function newestReleaseZip(): string
    {
        $candidates = glob(base_path('dist/jotter-release-*.zip')) ?: [];
        usort($candidates, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $candidates[0] ?? base_path('dist/jotter-release.zip');
    }

    private function isForbiddenPath(string $name): bool
    {
        if (preg_match('#(^|/)\.env(?:\..+)?$#i', $name) === 1 && ! str_ends_with($name, '/.env.example')) {
            return true;
        }

        return preg_match(
            '#(^|/)(?:id_(?:rsa|dsa|ecdsa|ed25519)|[^/]+\.(?:pem|p12|pfx|key))$#i',
            $name,
        ) === 1;
    }

    private function containsCredentialLiteral(string $line): bool
    {
        $credentialName = '(?:PASSWORD|PASSWD|SECRET|TOKEN|API_KEY|APP_KEY|PRIVATE_KEY|CLIENT_SECRET|CREDENTIALS?)';

        if (preg_match('/^\s*'.$credentialName.'\s*=\s*(.*?)\s*$/i', $line, $matches) === 1) {
            return trim($matches[1], " \t\"'") !== '';
        }

        if (preg_match('/["\']'.$credentialName.'["\']\s*(?:=>|[:=])\s*["\']([^"\']+)["\']/i', $line, $matches) === 1) {
            return ! $this->isNonSecretValue(trim($matches[1]));
        }

        if (preg_match('/(?:\$|const\s+|let\s+|var\s+)?'.$credentialName.'\s*=\s*["\']([^"\']+)["\']/i', $line, $matches) === 1) {
            return ! $this->isNonSecretValue(trim($matches[1]));
        }

        return false;
    }

    /**
     * Values that sit where a credential could but are not one: an empty string,
     * an Eloquent cast ('password' => 'hashed', 'credentials' => 'encrypted:array'),
     * or a value that is only a JavaScript template interpolation
     * (`JOTTER_MCP_TOKEN="${props.token}"` in the MCP client snippets).
     */
    private function isNonSecretValue(string $literal): bool
    {
        return $literal === ''
            || preg_match('/^(?:hashed|encrypted(?::[a-z\\\\]+)?)$/i', $literal) === 1
            || preg_match('/^\$\{[^{}]+\}$/', $literal) === 1;
    }
}
