<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Cancella dai file di log le righe più vecchie del periodo dichiarato
 * nell'informativa privacy (docs/13): i log contengono indirizzi IP.
 * Tocca solo i `*.log` della cartella indicata: mai database o backup.
 */
final class LogPruner
{
    public const RETENTION_MONTHS = 6;

    private const MONTHS = ['Jan' => 1, 'Feb' => 2, 'Mar' => 3, 'Apr' => 4, 'May' => 5, 'Jun' => 6,
        'Jul' => 7, 'Aug' => 8, 'Sep' => 9, 'Oct' => 10, 'Nov' => 11, 'Dec' => 12];

    /** @return array<string, int> nome file => byte cancellati (solo i file accorciati) */
    public static function prune(string $dir, \DateTimeImmutable $now): array
    {
        $cutoff = $now->modify('-' . self::RETENTION_MONTHS . ' months')->format('Y-m-d');
        $removed = [];
        foreach (glob($dir . '/*.log') ?: [] as $path) {
            $bytes = is_file($path) && !is_link($path) ? self::pruneFile($path, $cutoff) : 0;
            if ($bytes > 0) {
                $removed[basename($path)] = $bytes;
            }
        }

        return $removed;
    }

    /**
     * Toglie tutto ciò che precede la prima riga recente. Le righe senza data
     * (stack trace, note del cron) seguono quella datata che le precede.
     * Si riscrive lo stesso file, senza rinominarlo: nginx e PHP lo tengono aperto.
     */
    private static function pruneFile(string $path, string $cutoff): int
    {
        $file = @fopen($path, 'r+b');
        if ($file === false) {
            return 0;
        }
        $foundOld = false;
        $cut = null;
        while (true) {
            $position = (int) ftell($file);
            $line = fgets($file);
            if ($line === false) {
                break;
            }
            $date = self::lineDate($line);
            if ($date === null) {
                continue;
            }
            if ($date >= $cutoff) {
                $cut = $position;
                break;
            }
            $foundOld = true;
        }
        if (!$foundOld) {
            fclose($file);

            return 0;
        }

        // la coda da tenere passa da un file temporaneo
        $tail = tmpfile();
        if ($tail === false) {
            fclose($file);

            return 0;
        }
        $cut ??= (int) ftell($file);
        fseek($file, $cut);
        stream_copy_to_stream($file, $tail);
        $kept = (int) (fstat($tail)['size'] ?? 0);
        rewind($tail);
        rewind($file);
        stream_copy_to_stream($tail, $file);
        ftruncate($file, $kept);
        fclose($tail);
        fclose($file);

        return $cut;
    }

    /** Data (Y-m-d) di una riga di app, sync, cron, errori PHP o nginx; null se non c'è. */
    private static function lineDate(string $line): ?string
    {
        // [2026-12-22T04:31:21…]  [2026-12-22 04:31:21]  2026/12/22 04:31:21
        if (preg_match('~^\[?(\d{4})[-/](\d{2})[-/](\d{2})[T ]~', $line, $m) === 1) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        // [22-Dec-2026 04:31:21 …]  oppure  1.2.3.4 - - [22/Dec/2026:04:31:21 …]
        if (preg_match('~^(?:\S+ - .*?)?\[(\d{2})[-/]([A-Z][a-z]{2})[-/](\d{4})[: ]~', $line, $m) === 1
            && isset(self::MONTHS[$m[2]])) {
            return sprintf('%s-%02d-%s', $m[3], self::MONTHS[$m[2]], $m[1]);
        }

        return null;
    }
}
