<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * MCP discovery depends on the web-server config: many .htaccess templates deny
 * every dot path, which turns /.well-known/oauth-* into a silent 403 and
 * assistants report "couldn't connect" (guide §3.1, #500).
 */
final class WebServerConfigTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function configFiles(): array
    {
        $root = dirname(__DIR__, 2);

        return [
            'public/.htaccess' => [$root.'/public/.htaccess'],
            'docker/php/apache/vhost.conf' => [$root.'/docker/php/apache/vhost.conf'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('configFiles')]
    public function test_no_rule_denies_dot_paths_or_well_known(string $path): void
    {
        $this->assertFileExists($path);
        $config = (string) file_get_contents($path);

        foreach (preg_split('/\R/', $config) ?: [] as $number => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $this->assertFalse(self::deniesDotPaths($line), sprintf('%s:%d may deny /.well-known/oauth-*: %s', basename($path), $number + 1, $line));
        }
    }

    public function test_the_front_controller_drops_the_php_version_header(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2).'/public/index.php');

        $this->assertStringContainsString("header_remove('X-Powered-By');", $index);
        $this->assertLessThan(strpos($index, 'vendor/autoload.php'), strpos($index, 'header_remove'));
    }

    public function test_the_detector_catches_the_usual_dot_path_rules(): void
    {
        $this->assertTrue(self::deniesDotPaths('RewriteRule (^|/)\\. - [F]'));
        $this->assertTrue(self::deniesDotPaths('RewriteRule "/\\.|^\\.(?!well-known/)" - [F]'));
        $this->assertTrue(self::deniesDotPaths('<FilesMatch "^\\.">'));
        $this->assertTrue(self::deniesDotPaths('<DirectoryMatch "/\\.">'));
        $this->assertFalse(self::deniesDotPaths('RewriteRule ^ index.php [L]'));
        $this->assertFalse(self::deniesDotPaths('RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]'));
    }

    /**
     * A RewriteRule answering 403 for a pattern that starts a segment with a
     * dot, or a <FilesMatch>/<DirectoryMatch>/<LocationMatch> on such a pattern.
     */
    private static function deniesDotPaths(string $line): bool
    {
        $dotSegment = '(\\^|/|\\(\\^\\|/\\)|\\|)\\\\\.|well-known';

        if (preg_match('/^RewriteRule\s+"?(\S+?)"?\s+\S+\s+\[([^\]]*)\]/i', $line, $rule) === 1) {
            return preg_match('/(^|,)\s*(F|R=403|G)\s*(,|$)/i', $rule[2]) === 1
                && preg_match('#'.$dotSegment.'#', $rule[1]) === 1;
        }

        if (preg_match('/^<(FilesMatch|DirectoryMatch|LocationMatch)\s+"?([^">]+)"?>/i', $line, $block) === 1) {
            return preg_match('#'.$dotSegment.'#', $block[2]) === 1;
        }

        return false;
    }

    public function test_htaccess_sends_unknown_paths_to_the_front_controller(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/public/.htaccess');

        $this->assertMatchesRegularExpression('/RewriteCond %\{REQUEST_FILENAME\} !-f\s+RewriteRule \^ index\.php \[L\]/', $config);
        $this->assertStringContainsString('HTTP_AUTHORIZATION', $config, 'Bearer tokens must reach PHP');
    }
}
