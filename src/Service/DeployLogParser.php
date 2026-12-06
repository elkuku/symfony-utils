<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Service;

/**
 * Splits the log written by bin/deploy into runs.
 *
 * A run starts with a ">>>===" line followed by the date, and ends with a "<<<===" line.
 * A run without its end line (the script stopped early) is kept as unfinished, and lines
 * outside any run (e.g. an error before the script got going) become a run of their own.
 */
class DeployLogParser
{
    /**
     * @return list<DeployRun> in the order of the log, oldest first
     */
    public function parse(string $contents): array
    {
        $reader = new DeployLogReader();
        foreach (\explode("\n", $contents) as $line) {
            $reader->read($line);
        }

        return $reader->runs();
    }
}
