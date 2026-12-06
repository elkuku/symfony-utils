<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Service;

/**
 * Lays out the deploy runs as a month calendar (weeks from Monday to Sunday).
 *
 * Runs are referred to by their position in the log (oldest first), which stays the
 * same when new runs are appended.
 */
class DeployCalendar
{
    /** Worse statuses win when a day has several runs. */
    private const SEVERITY = [
        DeployRun::STATUS_OK => 0,
        DeployRun::STATUS_ERRORS => 1,
        DeployRun::STATUS_UNFINISHED => 2,
    ];

    /**
     * @param array<int, DeployRun> $runs     by their position in the log
     * @param \DateTimeImmutable    $month    any day of the month to show
     * @param ?int                  $selected the position of the selected run
     *
     * @return array{
     *     label: string,
     *     month: string,
     *     prev: ?string,
     *     next: ?string,
     *     weeks: list<list<?array{day: int, runs: list<int>, latest: ?int, status: ?string, selected: bool}>>,
     * }
     */
    public function build(array $runs, \DateTimeImmutable $month, ?int $selected = null): array
    {
        $first = $month->modify('first day of this month')->setTime(0, 0);
        $key = $first->format('Y-m');

        $months = $this->monthsWithRuns($runs);
        $earlier = \array_values(\array_filter($months, static fn (string $m): bool => $m < $key));
        $later = \array_values(\array_filter($months, static fn (string $m): bool => $m > $key));

        return [
            'label' => $first->format('F Y'),
            'month' => $key,
            'prev' => [] === $earlier ? null : $earlier[\count($earlier) - 1],
            'next' => $later[0] ?? null,
            'weeks' => $this->weeks($runs, $first, $selected),
        ];
    }

    /**
     * @param array<int, DeployRun> $runs
     *
     * @return list<string> the months (Y-m) with runs, oldest first
     */
    private function monthsWithRuns(array $runs): array
    {
        $months = [];
        foreach ($runs as $run) {
            $date = $run->startedAtDate();
            if (null !== $date) {
                $months[$date->format('Y-m')] = true;
            }
        }

        $months = \array_keys($months);
        \sort($months);

        return $months;
    }

    /**
     * @param array<int, DeployRun> $runs
     *
     * @return array<string, list<int>> the positions of the runs per day (Y-m-d), oldest first
     */
    private function runsByDay(array $runs): array
    {
        $byDay = [];
        foreach ($runs as $position => $run) {
            $date = $run->startedAtDate();
            if (null !== $date) {
                $byDay[$date->format('Y-m-d')][] = $position;
            }
        }

        return $byDay;
    }

    /**
     * @param array<int, DeployRun> $runs
     *
     * @return list<list<?array{day: int, runs: list<int>, latest: ?int, status: ?string, selected: bool}>>
     */
    private function weeks(array $runs, \DateTimeImmutable $first, ?int $selected): array
    {
        $byDay = $this->runsByDay($runs);
        $key = $first->format('Y-m');

        $weeks = [];
        $week = \array_fill(0, (int) $first->format('N') - 1, null);
        $daysInMonth = (int) $first->format('t');

        for ($day = 1; $day <= $daysInMonth; ++$day) {
            $positions = $byDay[$key.'-'.\str_pad((string) $day, 2, '0', \STR_PAD_LEFT)] ?? [];
            $week[] = $this->day($runs, $day, $positions, $selected);

            if (7 === \count($week)) {
                $weeks[] = $week;
                $week = [];
            }
        }

        if ([] !== $week) {
            $weeks[] = \array_pad($week, 7, null);
        }

        return $weeks;
    }

    /**
     * @param array<int, DeployRun> $runs
     * @param list<int>             $positions the runs of the day
     *
     * @return array{day: int, runs: list<int>, latest: ?int, status: ?string, selected: bool}
     */
    private function day(array $runs, int $day, array $positions, ?int $selected): array
    {
        return [
            'day' => $day,
            'runs' => $positions,
            'latest' => [] === $positions ? null : $positions[\count($positions) - 1],
            'status' => $this->worstStatus($runs, $positions),
            'selected' => null !== $selected && \in_array($selected, $positions, true),
        ];
    }

    /**
     * @param array<int, DeployRun> $runs
     * @param list<int>             $positions
     */
    private function worstStatus(array $runs, array $positions): ?string
    {
        $status = null;
        foreach ($positions as $position) {
            $runStatus = $runs[$position]->status();
            if (null === $status || self::SEVERITY[$runStatus] > self::SEVERITY[$status]) {
                $status = $runStatus;
            }
        }

        return $status;
    }
}
