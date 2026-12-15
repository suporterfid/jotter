<?php

namespace App\Domain\Security;

use RuntimeException;

/**
 * A write carried a credential. The message names the rule and the line,
 * never the value, so it is safe for API errors, logs and audit.
 */
final class SecretDetected extends RuntimeException
{
    public function __construct(public readonly string $rule, public readonly int $lineNumber, public readonly string $path = '')
    {
        parent::__construct(sprintf(
            'Refused: %sline %d looks like a credential (rule "%s"). Replace the value with the name of the variable or file where it lives.',
            $path === '' ? '' : $path.' ',
            $lineNumber,
            $rule,
        ));
    }
}
