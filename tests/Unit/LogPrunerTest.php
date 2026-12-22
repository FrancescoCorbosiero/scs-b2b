<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Support\LogPruner;
use PHPUnit\Framework\TestCase;

/** Scadenza a 6 mesi dei log (docs/13), nei formati di tutti i file in logs/. */
final class LogPrunerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/scs-logs-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function prune(string $name, string $content): string
    {
        file_put_contents($this->dir . '/' . $name, $content);
        LogPruner::prune($this->dir, new \DateTimeImmutable('2026-12-22 05:00:00'));

        return (string) file_get_contents($this->dir . '/' . $name);
    }

    public function testRemovesOldLinesInEveryFormat(): void
    {
        $formats = [
            'app.log' => ["[2026-06-21T10:00:00.1+02:00] app.INFO: x\n", "[2026-06-22T10:00:00.1+02:00] app.INFO: y\n"],
            'cron-sync.log' => ["[2026-01-01 10:00:00] status=ok\n[cron] senza data\n", "[2026-12-01 10:00:00] status=ok\n[cron] senza data\n"],
            'php-error.log' => ["[01-Jan-2026 10:00:00 Europe/Rome] PHP Warning\nStack trace\n", "[22-Dec-2026 04:00:00 Europe/Rome] PHP Warning\n"],
            'nginx-access.log' => ["1.2.3.4 - - [31/May/2026:10:00:00 +0200] \"GET / HTTP/1.1\"\n", "::1 - - [01/Dec/2026:10:00:00 +0100] \"GET /[01/Jan/2020: HTTP/1.1\"\n"],
            'nginx-error.log' => ["2026/02/01 10:00:00 [error] 7#7: x\n", "2026/12/01 10:00:00 [error] 7#7: y\n"],
        ];
        foreach ($formats as $name => [$old, $recent]) {
            self::assertSame($recent, $this->prune($name, $old . $recent), $name);
            self::assertSame($recent, $this->prune($name, $recent), $name . ' già pulito');
            self::assertSame('', $this->prune($name, $old), $name . ' tutto vecchio');
        }
    }

    public function testLeavesUndatedFilesAndOtherExtensionsAlone(): void
    {
        self::assertSame("riga\n", $this->prune('altro.log', "riga\n"));
        self::assertSame("[2020-01-01 00:00:00] x\n", $this->prune('backup.sql', "[2020-01-01 00:00:00] x\n"));
    }

    /** Un processo che tiene il file aperto in append continua a scrivere in coda. */
    public function testKeepsWorkingForProcessesWithTheFileOpen(): void
    {
        $path = $this->dir . '/app.log';
        $writer = fopen($path, 'ab');
        fwrite($writer, "[2020-01-01 00:00:00] vecchia\n[2026-12-01 00:00:00] nuova\n");
        LogPruner::prune($this->dir, new \DateTimeImmutable('2026-12-22'));
        fwrite($writer, "[2026-12-22 00:00:00] dopo\n");
        fclose($writer);
        self::assertSame("[2026-12-01 00:00:00] nuova\n[2026-12-22 00:00:00] dopo\n", file_get_contents($path));
    }
}
