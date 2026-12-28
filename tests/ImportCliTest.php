<?php

use PHPUnit\Framework\TestCase;

class ImportCliTest extends TestCase
{
    private const TOTALS = [
        'playerprofile' => 'playerID, playerName, skill, kills, deaths, games, kill_streak, death_streak',
        'playerdata_total' => '*',
        'eventdata1d_total' => '*',
        'eventdata2d_total' => '*',
    ];

    private int $exitCode = 0;

    private function importBaseq3(string $type = 'q3a', string $log = 'baseq3.log', string $prefix = ''): string
    {
        $this->resetDatabase();
        return $this->runImport($type, $log, $prefix);
    }

    private function resetDatabase(): void
    {
        exec('mysql -e "DROP DATABASE IF EXISTS vsp; CREATE DATABASE vsp" 2>&1', $ignored, $rc);
        if ($rc !== 0) {
            $this->markTestSkipped('MariaDB not available (run vsp-db-start)');
        }
    }

    private function runImport(string $type, string $log, string $prefix = '', string $config = 'cfg-default.php'): string
    {
        $root = dirname(__DIR__);
        $cmd = $prefix . escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 vsp.php -c ' . $config . ' -l ' . $type . ' -p savestate 1 ' . $log . ' 2>&1 </dev/null';
        exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $lines, $this->exitCode);
        return implode("\n", $lines);
    }

    private function query(string $sql): array
    {
        exec('mysql -N --delimiter=// vsp -e ' . escapeshellarg($sql) . ' 2>&1', $rows, $rc);
        $this->assertSame(0, $rc, implode("\n", $rows));
        return $rows;
    }

    private function totals(): array
    {
        $totals = ['games' => $this->query('SELECT COUNT(*) FROM vsp_gameprofile')];
        foreach (self::TOTALS as $table => $columns) {
            $totals[$table] = $this->query("SELECT $columns FROM vsp_$table");
            sort($totals[$table]);
        }
        return $totals;
    }

    public function testBaseq3ImportDoesNotUseUndefinedLogReadSize(): void
    {
        $this->assertStringNotContainsString('LOG_READ_SIZE', $this->importBaseq3());
    }

    public function testBaseq3ImportEmitsNoFgetcsvDeprecation(): void
    {
        $this->assertStringNotContainsString('fgetcsv', $this->importBaseq3());
    }

    public function testBaseq3ImportHasNoReferenceAssignmentNotice(): void
    {
        $this->assertStringNotContainsString('assigned by reference', $this->importBaseq3());
    }

    public function testBaseq3ImportHasNoUndefinedGameversion(): void
    {
        $this->assertStringNotContainsString('gameversion', $this->importBaseq3());
    }

    public function testBaseq3ImportHasNoPassByReferenceNotice(): void
    {
        $this->assertStringNotContainsString('passed by reference', $this->importBaseq3());
    }

    public function testBaseq3ImportStoresSavestateWithValue(): void
    {
        $this->importBaseq3();
        exec('mysql -N -e "SELECT value FROM vsp.vsp_savestate WHERE logfile LIKE \'%baseq3.log\'" 2>&1', $rows);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('last_shutdown_end_position', $rows[0]);
    }

    public function testBaseq3ImportReportsWholeSecondsWithoutFloatConversion(): void
    {
        $output = $this->importBaseq3();
        $this->assertMatchesRegularExpression('/processed in \d+m \d+s \(/', $output);
        $this->assertStringNotContainsString('Implicit conversion from float', $output);
    }

    public function testBaseq3ImportHasNoArrayOffsetWarningInVspPhp(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/array offset on (?:value of type )?\w+ in \S+vsp\.php on line/',
            $this->importBaseq3()
        );
    }

    public function testBaseq3ImportAwardSqlHasNoArrayOffsetWarning(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            "/array offset on (?:value of type )?\\w+ in \\S+ : eval\\(\\)'d code/",
            $this->importBaseq3()
        );
    }

    public function testXpImportHasNoUndefinedOpponentPlayerStats(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/Undefined (?:array key|index:) "?ExcessivePlayer/',
            $this->importBaseq3('q3a-xp', 'xp.log')
        );
    }

    public function testXpChatDuringGameIsStoredAsPlayerQuote(): void
    {
        $lines = file(dirname(__DIR__) . '/xp.log');
        array_splice($lines, 1021, 0, ["  3:39 say: Bitterman: hello there friend 7\n"]);
        $log = tempnam(sys_get_temp_dir(), 'xpchat');
        file_put_contents($log, implode('', $lines));

        $this->importBaseq3('q3a-xp', escapeshellarg($log));
        unlink($log);

        exec('mysql -N -e "SELECT dataValue FROM vsp.vsp_playerdata WHERE playerID=\'Bitterman\' AND dataName=\'quote\'" 2>&1', $rows);
        $this->assertSame(['hello there friend'], $rows);
    }

    public function testRa3ImportContinuesAfterClientUserinfoChanged(): void
    {
        $output = $this->importBaseq3('q3a-ra3', 'baseq3.log', 'timeout 15 ');

        $this->assertStringContainsString('processed in', $output);
        exec('mysql -N -e "SELECT kills, deaths FROM vsp.vsp_playerprofile WHERE playerID=\'Hossman\'" 2>&1', $rows);
        $this->assertSame(["6\t7"], $rows);
    }

    public function testTeamScoreBeforeTheFirstPlayerDoesNotAbortTheImport(): void
    {
        $emptyTeamGame = "  0:00 InitGame: \\g_gametype\\3\\mapname\\q3ctf1\n"
            . "  0:01 Exit: Timelimit hit.\n"
            . "  0:01 red:0  blue:0\n"
            . "  0:01 ShutdownGame:\n";

        $output = $this->importLog($emptyTeamGame . $emptyTeamGame);

        $this->assertStringContainsString('processed in', $output);
    }

    public function testPlayerNamesThatDifferOnlyInCaseAreImported(): void
    {
        $log = file_get_contents(dirname(__DIR__) . '/baseq3.log');

        $output = $this->importLog(str_replace('Daemia', 'hossman', $log));

        $this->assertStringContainsString('processed in', $output);
        exec('mysql -N -e "SELECT kills, deaths FROM vsp.vsp_playerprofile WHERE playerID=\'Hossman\'" 2>&1', $rows);
        $this->assertSame(["10\t11"], $rows);
    }

    public function testRetryAfterADatabaseErrorEqualsACleanImport(): void
    {
        $this->importBaseq3('q3a-osp', 'osp.log');
        $this->assertSame(0, $this->exitCode);
        $clean = $this->totals();

        $this->resetDatabase();
        $empty = tempnam(sys_get_temp_dir(), 'vsplog');
        file_put_contents($empty, "\n");
        $this->runImport('q3a-osp', escapeshellarg($empty));
        unlink($empty);
        // eventdata2d_total is written last. Failing in the second game leaves the first one stored.
        $this->query("CREATE TRIGGER fail BEFORE INSERT ON vsp_eventdata2d_total FOR EACH ROW
            IF (SELECT COUNT(*) FROM vsp_gameprofile) > 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'; END IF");

        $output = $this->runImport('q3a-osp', 'osp.log');
        $this->assertStringContainsString('forced', $output);
        $this->assertSame(1, $this->exitCode);
        $this->assertSame(['1'], $this->query('SELECT COUNT(*) FROM vsp_gameprofile'));

        $this->query('DROP TRIGGER fail');
        $this->runImport('q3a-osp', 'osp.log');
        $this->assertSame(0, $this->exitCode);
        $this->assertSame($clean, $this->totals());
    }

    public function testExistingMyIsamTablesAreConverted(): void
    {
        $this->importBaseq3();
        $this->query('ALTER TABLE vsp_playerprofile ENGINE=MyISAM');
        $this->query('CREATE TABLE foreign_table (id INT) ENGINE=MyISAM');
        $before = $this->totals();

        $this->runImport('q3a', 'baseq3.log');

        $this->assertSame(0, $this->exitCode);
        $this->assertSame($before, $this->totals());
        $engine = "SELECT engine FROM information_schema.tables WHERE table_schema = 'vsp' AND table_name = ";
        $this->assertSame(['InnoDB'], $this->query("$engine 'vsp_playerprofile'"));
        $this->assertSame(['MyISAM'], $this->query("$engine 'foreign_table'"));
    }

    public function testFailedDatabaseConnectionExitsWithAnError(): void
    {
        $this->resetDatabase();
        $this->query("CREATE OR REPLACE USER vsptest@localhost IDENTIFIED BY 'vsptest'");
        $config = 'cfg-test-' . getmypid() . '.php';
        $path = dirname(__DIR__) . "/pub/configs/$config";
        file_put_contents($path, "<?php require __DIR__ . '/cfg-default.php';"
            . " \$cfg['db']['username'] = \$cfg['db']['password'] = 'vsptest';");
        try {
            $output = $this->runImport('q3a', 'baseq3.log', '', $config);
        } finally {
            unlink($path);
            $this->query('DROP USER vsptest@localhost');
        }

        $this->assertStringContainsString('failed to create/connect to database', $output);
        $this->assertSame(1, $this->exitCode);
    }

    private function importLog(string $content): string
    {
        $log = tempnam(sys_get_temp_dir(), 'vsplog');
        file_put_contents($log, $content);
        $output = $this->importBaseq3('q3a-osp', escapeshellarg($log));
        unlink($log);
        return $output;
    }
}
