<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Tests\Git;

use Elkuku\SymfonyUtils\Git\GitInfo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class GitInfoTest extends TestCase
{
    private const string SHA = '0f24f42e1234567890abcdef1234567890abcdef';
    private const string OTHER_SHA = '93b421e51234567890abcdef1234567890abcdef';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/symfony-utils-git-'.\bin2hex(\random_bytes(4));
        new Filesystem()->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    private function dumpFile(string $path, string $contents): void
    {
        new Filesystem()->dumpFile($this->dir.'/'.$path, $contents);
    }

    public function testShaTxtWins(): void
    {
        $this->dumpFile('sha.txt', self::SHA."\n");
        $this->dumpFile('.git/HEAD', "ref: refs/heads/master\n");
        $this->dumpFile('.git/refs/heads/master', self::OTHER_SHA."\n");

        $gitInfo = new GitInfo($this->dir);

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertSame('master', $gitInfo->branch());
    }

    public function testCommitDetailsFromShaTxt(): void
    {
        $this->dumpFile('sha.txt', self::SHA."\nJane Doe\n2026-12-06T11:39:42-05:00\nAdd the thing\n");

        $gitInfo = new GitInfo($this->dir);

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertSame(
            ['author' => 'Jane Doe', 'date' => '2026-12-06T11:39:42-05:00', 'subject' => 'Add the thing'],
            $gitInfo->commitDetails(),
        );
    }

    public function testShaTxtWithOnlyTheHashHasNoDetailsWithoutGit(): void
    {
        $this->dumpFile('sha.txt', self::SHA."\n");

        $gitInfo = new GitInfo($this->dir);

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertNull($gitInfo->commitDetails());
    }

    public function testAnInvalidShaTxtIsIgnored(): void
    {
        $this->dumpFile('sha.txt', "fatal: not a git repository\n");
        $this->dumpFile('.git/HEAD', "ref: refs/heads/main\n");
        $this->dumpFile('.git/refs/heads/main', self::OTHER_SHA);

        self::assertSame(self::OTHER_SHA, new GitInfo($this->dir)->commit());
    }

    public function testReadsTheBranchRef(): void
    {
        $this->dumpFile('.git/HEAD', "ref: refs/heads/feature/x\n");
        $this->dumpFile('.git/refs/heads/feature/x', self::SHA."\n");

        $gitInfo = new GitInfo($this->dir);

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertSame('feature/x', $gitInfo->branch());
    }

    public function testReadsPackedRefs(): void
    {
        $this->dumpFile('.git/HEAD', "ref: refs/heads/master\n");
        $this->dumpFile('.git/packed-refs', \implode("\n", [
            '# pack-refs with: peeled fully-peeled sorted',
            self::OTHER_SHA.' refs/heads/other',
            self::SHA.' refs/heads/master',
            '^'.self::OTHER_SHA,
        ])."\n");

        self::assertSame(self::SHA, new GitInfo($this->dir)->commit());
    }

    public function testDetachedHead(): void
    {
        $this->dumpFile('.git/HEAD', self::SHA."\n");

        $gitInfo = new GitInfo($this->dir);

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertNull($gitInfo->branch());
    }

    public function testWorktreeReadsTheRefsOfTheMainRepository(): void
    {
        $this->dumpFile('.git', "gitdir: main/.git/worktrees/wt\n");
        $this->dumpFile('main/.git/worktrees/wt/HEAD', "ref: refs/heads/wt\n");
        $this->dumpFile('main/.git/worktrees/wt/commondir', "../..\n");
        $this->dumpFile('main/.git/refs/heads/wt', self::SHA."\n");

        $gitInfo = new GitInfo($this->dir);

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertSame('wt', $gitInfo->branch());
    }

    public function testFindsGitInAParentFolder(): void
    {
        $this->dumpFile('.git/HEAD', "ref: refs/heads/master\n");
        $this->dumpFile('.git/refs/heads/master', self::SHA."\n");
        $this->dumpFile('web/public/index.php', '');

        $gitInfo = new GitInfo($this->dir.'/web');

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertSame('master', $gitInfo->branch());
    }

    public function testShaTxtInTheProjectFolderWinsOverGitInAParentFolder(): void
    {
        $this->dumpFile('.git/HEAD', "ref: refs/heads/master\n");
        $this->dumpFile('.git/refs/heads/master', self::OTHER_SHA."\n");
        $this->dumpFile('web/sha.txt', self::SHA."\n");

        self::assertSame(self::SHA, new GitInfo($this->dir.'/web')->commit());
    }

    public function testWorktreeInAParentFolder(): void
    {
        $this->dumpFile('wt/.git', "gitdir: ../main/.git/worktrees/wt\n");
        $this->dumpFile('main/.git/worktrees/wt/HEAD', "ref: refs/heads/wt\n");
        $this->dumpFile('main/.git/worktrees/wt/commondir', "../..\n");
        $this->dumpFile('main/.git/refs/heads/wt', self::SHA."\n");
        $this->dumpFile('wt/web/public/index.php', '');

        $gitInfo = new GitInfo($this->dir.'/wt/web');

        self::assertSame(self::SHA, $gitInfo->commit());
        self::assertSame('wt', $gitInfo->branch());
    }

    public function testCommitDetailsFromGitLogInASubfolder(): void
    {
        // The src/ folder of this package's checkout: .git is one folder up.
        $details = new GitInfo(\dirname(__DIR__, 2).'/src')->commitDetails();

        if (null === $details) {
            self::markTestSkipped('Git or the repository of this package is not available.');
        }

        self::assertNotSame('', $details['subject']);
    }

    public function testNothingKnownWithoutShaTxtAndGit(): void
    {
        $gitInfo = new GitInfo($this->dir);

        self::assertNull($gitInfo->commit());
        self::assertNull($gitInfo->branch());
        self::assertNull($gitInfo->commitDetails());
    }

    public function testUnknownCommitOfAnUnbornBranch(): void
    {
        $this->dumpFile('.git/HEAD', "ref: refs/heads/master\n");

        $gitInfo = new GitInfo($this->dir);

        self::assertNull($gitInfo->commit());
        self::assertSame('master', $gitInfo->branch());
    }

    public function testCommitDetailsFromGitLog(): void
    {
        // The checkout of this package: a real repository without creating commits in the test.
        $gitInfo = new GitInfo(\dirname(__DIR__, 2));
        $details = $gitInfo->commitDetails();

        if (null === $details) {
            self::markTestSkipped('Git or the repository of this package is not available.');
        }

        self::assertNotSame('', $details['author']);
        self::assertNotSame('', $details['subject']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_ATOM, $details['date']));
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $gitInfo->commit());
    }
}
