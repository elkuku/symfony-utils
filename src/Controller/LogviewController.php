<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Controller;

use Elkuku\SymfonyUtils\Service\DeployCalendar;
use Elkuku\SymfonyUtils\Service\DeployLogParser;
use Elkuku\SymfonyUtils\Service\DeployRun;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;

/**
 * Shows one run of the deploy log, the newest by default, next to a calendar of all runs.
 *
 * Query parameters: "run" (the run's position in the log, oldest first) and "month" (Y-m).
 */
class LogviewController
{
    public function __construct(
        private readonly DeployLogParser $parser,
        private readonly Environment $twig,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly string $role,
        private readonly string $baseTemplate,
        private readonly string $logFile,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->authorizationChecker->isGranted($this->role)) {
            throw new AccessDeniedException();
        }

        [$runs, $error] = $this->readRuns();

        $now = new \DateTimeImmutable();
        $latest = [] === $runs ? null : \count($runs) - 1;

        // The requested run, or the newest one.
        $position = \filter_var($request->query->get('run'), \FILTER_VALIDATE_INT);
        $selected = false !== $position && isset($runs[$position]) ? $position : $latest;
        $run = null === $selected ? null : $runs[$selected];

        $sameDay = $this->sameDay($runs, $run);

        return new Response($this->twig->render('@ElkukuSymfonyUtils/system/logview.html.twig', [
            'base_template' => $this->baseTemplate,
            'log_file' => $this->logFile,
            'error' => $error,
            'run_count' => \count($runs),
            'failed_count' => \count(\array_filter($runs, static fn (DeployRun $r): bool => DeployRun::STATUS_OK !== $r->status())),
            'latest_ago' => null === $latest ? null : $runs[$latest]->startedAgo($now),
            'calendar' => new DeployCalendar()->build($runs, $this->month($request, $run, $now), $selected),
            'undated' => \array_filter($runs, static fn (DeployRun $r): bool => !$r->startedAtDate() instanceof \DateTimeImmutable),
            'selected' => $selected,
            'is_latest' => null !== $selected && $selected === $latest,
            'run' => $run,
            'run_date' => $run?->startedAtDate(),
            'run_ago' => $run?->startedAgo($now),
            'same_day' => \count($sameDay) > 1 ? $sameDay : [],
        ]));
    }

    /**
     * @return array{list<DeployRun>, ?string} the runs, oldest first, and an error if the log can't be read
     */
    private function readRuns(): array
    {
        if (!\is_file($this->logFile)) {
            return [[], 'No deploy log found at '.$this->logFile];
        }

        $contents = @\file_get_contents($this->logFile);
        if (false === $contents) {
            return [[], 'The deploy log could not be read: '.$this->logFile];
        }

        return [$this->parser->parse($contents), null];
    }

    /**
     * The requested month (Y-m), or the one of the selected run, or the current one.
     */
    private function month(Request $request, ?DeployRun $run, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $month = (string) $request->query->get('month', '');

        return 1 === \preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)
            ? new \DateTimeImmutable($month.'-01')
            : ($run?->startedAtDate() ?? $now);
    }

    /**
     * The runs on the same day as the selected one, for switching between them.
     *
     * @param list<DeployRun> $runs
     *
     * @return list<array{position: int, run: DeployRun}>
     */
    private function sameDay(array $runs, ?DeployRun $run): array
    {
        $day = $run?->startedAtDate()?->format('Y-m-d');
        if (null === $day) {
            return [];
        }

        $sameDay = [];
        foreach ($runs as $i => $other) {
            if ($other->startedAtDate()?->format('Y-m-d') === $day) {
                $sameDay[] = ['position' => $i, 'run' => $other];
            }
        }

        return $sameDay;
    }
}
