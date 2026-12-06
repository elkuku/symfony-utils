<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Twig;

use Elkuku\SymfonyUtils\Git\GitInfo;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * git_commit(): the full hash of the deployed or checked out commit, or null.
 *
 *     {% if git_commit() %}v {{ git_commit()|slice(0, 7) }}{% endif %}
 */
class GitExtension extends AbstractExtension
{
    public function __construct(private readonly GitInfo $gitInfo)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('git_commit', $this->gitInfo->commit(...)),
        ];
    }
}
