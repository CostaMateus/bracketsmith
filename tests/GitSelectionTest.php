<?php

namespace BracketSmith\Tests;

use BracketSmith\Filesystem\GitSelection;
use BracketSmith\Pipeline\Process;
use PHPUnit\Framework\TestCase;

final class GitSelectionTest extends TestCase
{
    public function test_reference_is_a_single_ref_or_hash(): void
    {
        foreach ( [ 'main', 'refs/heads/feature/test', 'v1.2.3', str_repeat( 'a', 40 ) ] as $reference )
            $this->assertTrue( GitSelection::validReference( $reference ) );
        foreach ( [ '', '--all', 'main..HEAD', 'main~2', 'HEAD@{1}', 'HEAD:path.php', 'HEAD^', "main\n" ] as $reference )
            $this->assertFalse( GitSelection::validReference( $reference ) );
    }

    public function test_dirty_selection_leaves_index_unchanged(): void
    {
        $root = sys_get_temp_dir() . '/bsm-git-' . bin2hex( random_bytes( 8 ) );
        mkdir( $root );
        $root = realpath( $root );
        try {
            try {
                Process::run( [ 'git', '--version' ], $root );
            } catch ( \Throwable $error ) {
                $this->markTestSkipped( 'Git unavailable.' );
            }
            Process::run( [ 'git', 'init', '-q' ], $root );
            mkdir( $root . '/app' );
            file_put_contents( $root . '/app/a.php', '<?php return [1];' );
            Process::run( [ 'git', 'add', 'app/a.php' ], $root );
            file_put_contents( $root . '/app/with space.php', '<?php return [2];' );
            file_put_contents( $root . '/app/view.blade.php', '<?php return [3];' );
            file_put_contents( $root . '/.gitignore', 'ignored.php' );
            file_put_contents( $root . '/app/ignored.php', '<?php return [4];' );
            $index = file_get_contents( $root . '/.git/index' );
            $git = new GitSelection( $root );
            $this->assertSame( [ 'app/a.php', 'app/with space.php' ], $git->select( [ $root . '/app' ], false, [], null ) );
            $this->assertSame( $index, file_get_contents( $root . '/.git/index' ) );
            Process::run( [ 'git', '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-qm', 'first' ], $root );
            Process::run( [ 'git', 'tag', 'base' ], $root );
            file_put_contents( $root . '/app/a.php', '<?php return [3];' );
            Process::run( [ 'git', '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-qam', 'second' ], $root );
            $this->assertSame( [ 'app/a.php', 'app/with space.php' ], $git->select( [ $root . '/app' ], false, [], 'base' ) );
            $old = getenv( 'GIT_INDEX_FILE' );
            putenv( 'GIT_INDEX_FILE=' . $root . '/elsewhere' );
            try {
                new GitSelection( $root );
                $this->fail( 'Git index redirection was accepted.' );
            } catch ( \BracketSmith\Pipeline\ProcessFailure $error ) {
                $this->assertSame( 'GIT_REPOSITORY', $error->diagnostic );
            } finally {
                putenv( $old === false ? 'GIT_INDEX_FILE' : 'GIT_INDEX_FILE=' . $old );
            }
            Process::run( [ 'git', 'config', 'core.fsmonitor', 'invalid-command' ], $root );
            try {
                new GitSelection( $root );
                $this->fail( 'External fsmonitor was accepted.' );
            } catch ( \BracketSmith\Pipeline\ProcessFailure $error ) {
                $this->assertSame( 'GIT_REPOSITORY', $error->diagnostic );
            }
        } finally {
            $iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
            foreach ( $iterator as $item ) {
                if ( $item->isDir() && !$item->isLink() )
                    rmdir( $item->getPathname() );
                else {
                    if ( DIRECTORY_SEPARATOR === '\\' && !$item->isLink() )
                        chmod( $item->getPathname(), 0600 );
                    unlink( $item->getPathname() );
                }
            }
            rmdir( $root );
        }
    }
}
