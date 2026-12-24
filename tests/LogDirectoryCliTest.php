<?php

use PHPUnit\Framework\TestCase;

/** [logFilename] may be a directory: that is also what an FTP download of a whole directory hands to the parser. */
class LogDirectoryCliTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/vsp-dir-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** Splits xp.log (4 stored games) into games_1.log (preamble) and one file per InitGame up to games_15.log */
    private function splitXpLog(): void
    {
        $parts = preg_split('/^(?=\s*[\d:.]+ InitGame:)/m', file_get_contents(dirname(__DIR__) . '/xp.log'), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($parts as $i => $part) {
            file_put_contents($this->dir . '/games_' . ($i + 1) . '.log', $part);
        }
    }

    private function resetDatabase(): void
    {
        exec('mysql -e "DROP DATABASE IF EXISTS vsp; CREATE DATABASE vsp" 2>&1', $ignored, $rc);
        if ($rc !== 0) {
            $this->markTestSkipped('MariaDB not available (run vsp-db-start)');
        }
    }

    private function import(string $options = '-l q3a-xp -p savestate 1'): string
    {
        exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . escapeshellarg(PHP_BINARY)
            . ' -d display_errors=1 -d error_reporting=-1 vsp.php ' . $options . ' '
            . escapeshellarg($this->dir . '/') . ' 2>&1 </dev/null', $lines);
        return implode("\n", $lines);
    }

    public function testEveryFileOfADirectoryIsImportedWithSavestate(): void
    {
        $this->resetDatabase();
        $this->splitXpLog();

        $this->assertStringContainsString("games: parsed: 4\tinserted: 4\t", $this->import());
    }

    public function testSecondImportOfADirectoryOnlyReadsNewGames(): void
    {
        $this->resetDatabase();
        $this->splitXpLog();
        rename($this->dir . '/games_15.log', $this->dir . '.later');
        $this->import();
        rename($this->dir . '.later', $this->dir . '/games_15.log');

        $this->assertStringContainsString("games: parsed: 1\tinserted: 1\t", $this->import());
    }

    public function testFilesAreImportedInNaturalOrder(): void
    {
        $this->resetDatabase();
        $this->splitXpLog();

        $output = $this->import();

        $this->assertStringContainsString('games_2.log', $output);
        $this->assertLessThan(strpos($output, 'games_10.log'), strpos($output, 'games_2.log'));
    }

    public function testSubdirectoriesAndHiddenFilesAreSkipped(): void
    {
        $this->resetDatabase();
        copy(dirname(__DIR__) . '/xp.log', $this->dir . '/games.log');
        mkdir($this->dir . '/archive');
        copy(dirname(__DIR__) . '/baseq3.log', $this->dir . '/.hidden.log');

        $output = $this->import();

        $this->assertStringContainsString("games: parsed: 4\tinserted: 4\t", $output);
        $this->assertStringNotContainsString('Is a directory', $output);
    }

    public function testDirectoryImportWorksForExcessivePlus103Logs(): void
    {
        $this->resetDatabase();
        $this->splitXpLog();

        $output = $this->import('-l q3a-xp -p savestate 1 xp_version 103');

        $this->assertStringNotContainsString('Fatal error', $output);
        $this->assertStringContainsString("games: parsed: 4\tinserted: 4\t", $output);
    }
}
