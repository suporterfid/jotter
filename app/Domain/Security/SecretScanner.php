<?php

namespace App\Domain\Security;

/**
 * Refuses note writes that carry a plaintext credential (#473). Brains in
 * GitHub repositories have a pre-commit hook for this, but Jotter commits
 * through the API, so the hook never runs: the check lives here, before the
 * bytes reach the vault. Matched values never leave this class: callers get
 * the rule id and the line number only.
 *
 * Pulls of external edits (GitHub) are not scanned: those bytes are already
 * in git history.
 */
final class SecretScanner
{
    /**
     * Default rules, the same set as the brains' `.githooks/pre-commit`, plus
     * Jotter's own token prefixes. `config('jotter.secret_scan.patterns')`
     * adds more (id => PCRE without delimiters).
     */
    public const DEFAULT_PATTERNS = [
        'github-token' => 'gh[opsu]_[A-Za-z0-9]{20,}',
        'github-fine-grained-token' => 'github_pat_[A-Za-z0-9_]{20,}',
        'aws-access-key-id' => 'AKIA[0-9A-Z]{16}',
        'openai-style-key' => 'sk-[A-Za-z0-9_-]{20,}',
        'ak-key' => 'ak_[A-Za-z0-9_-]{20,}',
        'tailscale-key' => 'tskey-[A-Za-z0-9-]{16,}',
        'slack-token' => 'xox[abprs]-[A-Za-z0-9-]{10,}',
        'private-key' => '-----BEGIN [A-Z ]*PRIVATE KEY',
        'asaas-key' => '\$aact_[A-Za-z0-9_-]{20,}',
        'laravel-app-key' => 'base64:[A-Za-z0-9+\/=]{40,}',
        // A value after KEY=, not a placeholder (<...>, `...`, $VAR, ${VAR}).
        'env-assignment' => '(?:APP_KEY|_PASSWORD|_SECRET|_API_KEY)=[^\s<`$][^\s<`]{7,}',
        'url-credentials' => '[a-z]+:\/\/[^\/:@\s]+:[^\/@\s]{6,}@',
        'jotter-token' => 'jt_(?:mkt|oat|ort|oac|ocs)_[A-Za-z0-9]{32,}',
    ];

    /** @var array<string, string>|null */
    private ?array $compiled = null;

    /**
     * @param array<string, string>|null $patterns id => PCRE body; null = defaults + config
     */
    public function __construct(private readonly ?array $patterns = null) {}

    public function enabled(): bool
    {
        return (bool) config('jotter.secret_scan.enabled', true);
    }

    /**
     * First match, or null. Never returns the matched value.
     *
     * @return array{rule: string, line: int}|null
     */
    public function find(string $content): ?array
    {
        if (! $this->enabled() || $content === '') {
            return null;
        }

        $first = null;
        foreach ($this->rules() as $rule => $regex) {
            if (preg_match($regex, $content, $match, PREG_OFFSET_CAPTURE) === 1) {
                $line = substr_count(substr($content, 0, (int) $match[0][1]), "\n") + 1;
                if ($first === null || $line < $first['line']) {
                    $first = ['rule' => $rule, 'line' => $line];
                }
            }
        }

        return $first;
    }

    /**
     * @throws SecretDetected
     */
    public function assertClean(string $content, string $path = ''): void
    {
        $found = $this->find($content);
        if ($found !== null) {
            throw new SecretDetected($found['rule'], $found['line'], $path);
        }
    }

    /**
     * Audit trail of a refusal: rule, line, path and channel, never the value.
     */
    public static function audit(SecretDetected $refusal, \App\Models\Workspace $workspace, ?string $actorId, string $channel): void
    {
        app(\App\Domain\Audit\AuditRecorder::class)->record(
            event: \App\Domain\Audit\AuditEvent::VAULT_SECRET_WRITE_REFUSED,
            tenantId: $workspace->tenant_id,
            workspaceId: $workspace->id,
            actorId: $actorId,
            metadata: ['rule' => $refusal->rule, 'line' => $refusal->lineNumber, 'path' => mb_substr($refusal->path, 0, 700), 'channel' => $channel],
        );
    }

    /**
     * @return array<string, string>
     */
    private function rules(): array
    {
        if ($this->compiled !== null) {
            return $this->compiled;
        }

        $patterns = $this->patterns ?? array_merge(self::DEFAULT_PATTERNS, (array) config('jotter.secret_scan.patterns', []));
        $compiled = [];
        foreach ($patterns as $rule => $body) {
            $regex = '/'.str_replace('/', '\/', str_replace('\/', '/', (string) $body)).'/';
            if (@preg_match($regex, '') !== false) {
                $compiled[(string) $rule] = $regex;
            }
        }

        return $this->compiled = $compiled;
    }
}
