<?php

namespace App\Console\Concerns;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * For output that must reach the reader byte for byte: JSON and generated
 * passwords. `$this->line()` goes through Symfony's formatter, which turns `\<`
 * into `<` and drops `<info>` or `</>`: a password was shown wrong, and a JSON
 * document stopped parsing. `OutputFormatter::escape()` is not enough, because
 * it leaves an existing `\<` as it is.
 */
trait WritesRawLines
{
    private function rawLine(string $text): void
    {
        $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
    }
}
