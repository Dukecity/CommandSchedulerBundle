<?php

namespace Dukecity\CommandSchedulerBundle\Service;

use Symfony\Component\Console\Output\Output;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Passes the output of a scheduled command on to its log output (log file or nowhere) and keeps the end of it for the
 * execution history (option "execution_history.output_length").
 *
 * Only the last bytes are kept in memory, whatever the command writes.
 */
final class TailOutput extends Output
{
    private string $buffer = '';
    private bool $truncated = false;

    /**
     * @param int $length characters kept (at least 1)
     */
    public function __construct(
        private readonly OutputInterface $inner,
        private readonly int $length,
        int $verbosity = self::VERBOSITY_NORMAL,
    ) {
        if ($length < 1) {
            throw new \InvalidArgumentException('The output tail must keep at least one character.');
        }

        // not decorated: the history stores plain text
        parent::__construct($verbosity, false);
    }

    /**
     * The end of the output: plain text (no ANSI sequences), at most "length" characters, a leading "…" if cut; null
     * if the command wrote nothing.
     */
    public function getTail(): ?string
    {
        // escape sequences (colors, cursor movements) of commands that decorate their output themselves
        $text = (string) preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]|\e[@-_]/', '', $this->buffer);
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
        $text = rtrim($text);

        if ('' === trim($text)) {
            return null;
        }

        if ($this->truncated || mb_strlen($text) > $this->length) {
            return '…'.mb_substr($text, -($this->length - 1));
        }

        return $text;
    }

    protected function doWrite(string $message, bool $newline): void
    {
        $this->inner->write($message, $newline, self::OUTPUT_RAW | self::VERBOSITY_QUIET);

        $this->buffer .= $message.($newline ? "\n" : '');

        // at most 4 bytes per character, cut only now and then (not on every write)
        $keep = 4 * $this->length + 4;
        if (strlen($this->buffer) > 2 * $keep + 8192) {
            $this->buffer = substr($this->buffer, -$keep);
            $this->truncated = true;
        }
    }
}
