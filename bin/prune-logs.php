#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Toglie dai file in logs/ le righe più vecchie di 6 mesi (docs/13): lo
 * dichiara l'informativa privacy. Lo lancia il cron una volta al giorno.
 * Scrive una riga solo quando cancella qualcosa.
 */

use App\Support\LogPruner;

require dirname(__DIR__) . '/vendor/autoload.php';

foreach (LogPruner::prune(dirname(__DIR__) . '/logs', new DateTimeImmutable()) as $name => $bytes) {
    printf("[%s] log: tolte da %s le righe oltre %d mesi (%d byte)\n", date('Y-m-d H:i:s'), $name, LogPruner::RETENTION_MONTHS, $bytes);
}
