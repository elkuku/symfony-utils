<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Git;

/**
 * The commit and branch the project runs.
 *
 * On a server, bin/deploy writes the deployed commit to sha.txt (see DEPLOY_GIT_DIR). Without
 * that file, e.g. locally, the commit and the branch are read from the files in .git/.
 */
class GitInfo
{
    private const string SHA_PATTERN = '/^[0-9a-f]{40}$/';

    /** @var array{commit: ?string, branch: ?string}|null */
    private ?array $head = null;

    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * The full hash of the commit, or null if it is unknown.
     */
    public function commit(): ?string
    {
        $sha = $this->readFile($this->projectDir.'/sha.txt');
        if (null !== $sha && 1 === \preg_match(self::SHA_PATTERN, $sha)) {
            return $sha;
        }

        return $this->head()['commit'];
    }

    /**
     * The checked out branch, or null on a detached HEAD or without .git/.
     */
    public function branch(): ?string
    {
        return $this->head()['branch'];
    }

    /**
     * Author, date (ISO 8601) and subject of the checked out commit, from "git log".
     * Null if Git or the repository is not available.
     *
     * @return array{author: string, date: string, subject: string}|null
     */
    public function lastCommit(): ?array
    {
        if (!\is_dir($this->projectDir.'/.git') && !\is_file($this->projectDir.'/.git')) {
            return null;
        }

        $command = 'git -C '.\escapeshellarg($this->projectDir).' log -1 --format=%an%x00%aI%x00%s 2>/dev/null';
        $output = [];
        $exitCode = 1;
        @\exec($command, $output, $exitCode);

        $parts = \explode("\0", \implode("\n", $output));
        if (0 !== $exitCode || 3 !== \count($parts)) {
            return null;
        }

        return ['author' => $parts[0], 'date' => $parts[1], 'subject' => $parts[2]];
    }

    /**
     * @return array{commit: ?string, branch: ?string}
     */
    private function head(): array
    {
        return $this->head ??= $this->readHead();
    }

    /**
     * @return array{commit: ?string, branch: ?string}
     */
    private function readHead(): array
    {
        $gitDir = $this->gitDir();
        $head = null === $gitDir ? null : $this->readFile($gitDir.'/HEAD');
        if (null === $gitDir || null === $head) {
            return ['commit' => null, 'branch' => null];
        }

        if (!\str_starts_with($head, 'ref: ')) {
            // A detached HEAD holds the commit itself.
            return ['commit' => 1 === \preg_match(self::SHA_PATTERN, $head) ? $head : null, 'branch' => null];
        }

        $ref = \substr($head, 5);
        $branch = \str_starts_with($ref, 'refs/heads/') ? \substr($ref, 11) : null;

        return ['commit' => $this->resolveRef($this->commonDir($gitDir), $ref), 'branch' => $branch];
    }

    /**
     * The .git folder, or the one a .git file points to (a worktree or submodule).
     */
    private function gitDir(): ?string
    {
        $git = $this->projectDir.'/.git';
        if (\is_dir($git)) {
            return $git;
        }

        $pointer = $this->readFile($git);
        if (null === $pointer || !\str_starts_with($pointer, 'gitdir: ')) {
            return null;
        }

        $dir = \substr($pointer, 8);

        return \str_starts_with($dir, '/') ? $dir : $this->projectDir.'/'.$dir;
    }

    /**
     * Where the refs are: a worktree keeps them in the main repository.
     */
    private function commonDir(string $gitDir): string
    {
        $common = $this->readFile($gitDir.'/commondir');
        if (null === $common) {
            return $gitDir;
        }

        return \str_starts_with($common, '/') ? $common : $gitDir.'/'.$common;
    }

    private function resolveRef(string $gitDir, string $ref): ?string
    {
        $sha = $this->readFile($gitDir.'/'.$ref);
        if (null !== $sha) {
            return 1 === \preg_match(self::SHA_PATTERN, $sha) ? $sha : null;
        }

        // "git gc" moves refs into packed-refs: "<sha> <ref>" per line.
        foreach (\explode("\n", $this->readFile($gitDir.'/packed-refs') ?? '') as $line) {
            $parts = \explode(' ', \trim($line), 2);
            if (2 === \count($parts) && $parts[1] === $ref && 1 === \preg_match(self::SHA_PATTERN, $parts[0])) {
                return $parts[0];
            }
        }

        return null;
    }

    /**
     * The trimmed contents of a file, or null if it doesn't exist, can't be read or is empty.
     */
    private function readFile(string $path): ?string
    {
        if (!\is_file($path)) {
            return null;
        }

        $contents = @\file_get_contents($path);
        $contents = false === $contents ? '' : \trim($contents);

        return '' === $contents ? null : $contents;
    }
}
