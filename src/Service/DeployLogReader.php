<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Service;

/**
 * Reads the lines of one deploy log and collects its runs, for DeployLogParser.
 *
 * @internal
 */
final class DeployLogReader
{
    private const START = '>>>===';

    private const END = '<<<===';

    /** @var list<DeployRun> */
    private array $runs = [];

    /** Whether a ">>>===" line started the current run. */
    private bool $open = false;

    private ?string $startedAt = null;

    /** @var list<string> */
    private array $lines = [];

    public function read(string $line): void
    {
        $line = \rtrim($line);

        if (\str_starts_with($line, self::START)) {
            $this->flush(false);
            $this->open = true;
        } elseif (\str_starts_with($line, self::END)) {
            // An end line outside a run is ignored.
            if ($this->open) {
                $this->flush(true);
            }
        } elseif ('' === \trim($line)) {
            return;
        } elseif ($this->open && null === $this->startedAt) {
            $this->startedAt = \trim($line);
        } else {
            $this->lines[] = $line;
        }
    }

    /**
     * @return list<DeployRun> in the order of the log, oldest first
     */
    public function runs(): array
    {
        $this->flush(false);

        return $this->runs;
    }

    private function flush(bool $finished): void
    {
        if ($this->open || [] !== $this->lines) {
            // A run that ended before its date line still gets a title.
            $title = $this->open ? ($this->startedAt ?? '(no date)') : null;
            $this->runs[] = new DeployRun($title, \implode("\n", $this->lines), $finished);
        }

        $this->open = false;
        $this->startedAt = null;
        $this->lines = [];
    }
}
