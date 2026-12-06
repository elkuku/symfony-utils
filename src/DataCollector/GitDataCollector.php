<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\DataCollector;

use Elkuku\SymfonyUtils\Git\GitInfo;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;

/**
 * The Git panel of the web profiler toolbar: branch, commit and the last commit's details.
 */
class GitDataCollector extends DataCollector
{
    public const string NAME = 'elkuku_symfony_utils.git';

    public function __construct(private readonly GitInfo $gitInfo)
    {
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $this->data = [
            'branch' => $this->gitInfo->branch(),
            'commit' => $this->gitInfo->commit(),
            'last_commit' => $this->gitInfo->commitDetails(),
        ];
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getBranch(): ?string
    {
        $branch = $this->data['branch'] ?? null;

        return \is_string($branch) ? $branch : null;
    }

    public function getCommit(): ?string
    {
        $commit = $this->data['commit'] ?? null;

        return \is_string($commit) ? $commit : null;
    }

    /**
     * @return array{author: string, date: string, subject: string}|null
     */
    public function getLastCommit(): ?array
    {
        $lastCommit = $this->data['last_commit'] ?? null;
        if (!\is_array($lastCommit)
            || !\is_string($lastCommit['author'] ?? null)
            || !\is_string($lastCommit['date'] ?? null)
            || !\is_string($lastCommit['subject'] ?? null)
        ) {
            return null;
        }

        return ['author' => $lastCommit['author'], 'date' => $lastCommit['date'], 'subject' => $lastCommit['subject']];
    }
}
