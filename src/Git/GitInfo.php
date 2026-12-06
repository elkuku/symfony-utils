<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Git;

/**
 * The commit and branch the project runs.
 *
 * On a server, bin/deploy writes the deployed commit to sha.txt (see DEPLOY_GIT_DIR): its hash
 * on the first line, then its author, date and subject. Without that file, e.g. locally, the
 * commit and the branch are read from the files in .git/, the details with "git log". Like Git, it looks for .git
 * in the project folder and then in its parents, e.g. for a Symfony app in a subfolder of the repository.
 */
class GitInfo
{
    private const string SHA_PATTERN = '/^[0-9a-f]{40}$/';

    /** @var array{commit: ?string, branch: ?string}|null */
    private ?array $head = null;

    /** @var list<string>|null the lines of sha.txt, if its first line is a commit */
    private ?array $shaTxt = null;

    private bool $shaTxtRead = false;

    /** @var array{author: string, date: string, subject: string}|false|null false: not read yet */
    private array|false|null $details = false;

    /** @var string|false|null false: not looked for yet */
    private string|false|null $gitDir = false;

    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * The full hash of the commit, or null if it is unknown.
     */
    public function commit(): ?string
    {
        return $this->shaTxt()[0] ?? $this->head()['commit'];
    }

    /**
     * The checked out branch, or null on a detached HEAD or without .git/.
     */
    public function branch(): ?string
    {
        return $this->head()['branch'];
    }

    /**
     * Author, date (ISO 8601) and subject of the commit: from sha.txt, or else from "git log".
     * Null if they are unknown, e.g. an older sha.txt with only the hash on a server without Git.
     *
     * @return array{author: string, date: string, subject: string}|null
     */
    public function commitDetails(): ?array
    {
        if (false === $this->details) {
            $this->details = $this->readDetails();
        }

        return $this->details;
    }

    /**
     * @return array{author: string, date: string, subject: string}|null
     */
    private function readDetails(): ?array
    {
        $shaTxt = $this->shaTxt();
        if (null !== $shaTxt && 4 <= \count($shaTxt)) {
            return ['author' => $shaTxt[1], 'date' => $shaTxt[2], 'subject' => $shaTxt[3]];
        }

        $commit = $this->commit();
        if (null === $commit || null === $this->gitDir()) {
            return null;
        }

        $command = 'git -C '.\escapeshellarg($this->projectDir).' log -1 --format=%an%x00%aI%x00%s '.$commit.' 2>/dev/null';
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
     * The lines of sha.txt, or null if it doesn't exist or its first line is no commit.
     *
     * @return list<string>|null
     */
    private function shaTxt(): ?array
    {
        if (!$this->shaTxtRead) {
            $this->shaTxtRead = true;
            $contents = $this->readFile($this->projectDir.'/sha.txt');
            $lines = null === $contents ? [] : \array_map(\trim(...), \explode("\n", $contents));
            $this->shaTxt = isset($lines[0]) && 1 === \preg_match(self::SHA_PATTERN, $lines[0]) ? $lines : null;
        }

        return $this->shaTxt;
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
     * The .git folder of the project folder or the nearest parent with one, or the folder a .git file
     * points to (a worktree or submodule).
     */
    private function gitDir(): ?string
    {
        if (false === $this->gitDir) {
            $this->gitDir = $this->findGitDir();
        }

        return $this->gitDir;
    }

    private function findGitDir(): ?string
    {
        $dir = $this->projectDir;

        while (true) {
            $git = $dir.'/.git';
            if (\is_dir($git)) {
                return $git;
            }

            if (\is_file($git)) {
                $pointer = $this->readFile($git);
                if (null === $pointer || !\str_starts_with($pointer, 'gitdir: ')) {
                    return null;
                }

                $target = \substr($pointer, 8);

                return \str_starts_with($target, '/') ? $target : $dir.'/'.$target;
            }

            $parent = \dirname($dir);
            if ($parent === $dir || '' === $parent || '.' === $parent) {
                return null;
            }

            $dir = $parent;
        }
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
