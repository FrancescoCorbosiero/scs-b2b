#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Spedisce un blocco di email della newsletter in coda (docs/11). Lo lancia
 * il container cron ogni minuto (docker/cron/sync-loop.sh); a mano serve
 * solo in sviluppo o per sbloccare una coda.
 *
 * Uso: php bin/send-newsletter.php [--limit=N]
 *   --limit=N  email massime in questo giro (default NEWSLETTER_PER_MINUTE, 60)
 *
 * Senza nulla in coda non stampa niente (il log del cron resta pulito).
 * Exit code: 0 = ok, 1 = errore.
 */

use App\Repository\NewsletterRepository;
use App\Service\NewsletterService;
use App\Support\Config;
use DI\ContainerBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
if (is_file($root . '/.env')) {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
}

$builder = new ContainerBuilder();
$builder->addDefinitions(require $root . '/config/container.php');
$container = $builder->build();
$config = $container->get(Config::class);
date_default_timezone_set($config->str('APP_TIMEZONE', 'Europe/Rome'));

$limit = max(1, $config->int('NEWSLETTER_PER_MINUTE', 60));
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m) === 1) {
        $limit = max(1, (int) $m[1]);
    }
}

try {
    $repository = $container->get(NewsletterRepository::class);
    // righe rimaste "in invio" da un giro interrotto: un solo giro alla
    // volta (il cron è sequenziale), quindi sono orfane
    $interrupted = $repository->failInterrupted();
    $result = $container->get(NewsletterService::class)->processQueue($limit);
} catch (\Throwable $e) {
    fwrite(STDERR, sprintf("[%s] newsletter: errore %s\n", date('Y-m-d H:i:s'), $e->getMessage()));
    exit(1);
}

if ($interrupted + $result['sent'] + $result['failed'] + $result['skipped'] > 0) {
    printf(
        "[%s] newsletter: inviate=%d fallite=%d saltate=%d interrotte=%d\n",
        date('Y-m-d H:i:s'),
        $result['sent'],
        $result['failed'],
        $result['skipped'],
        $interrupted,
    );
}
exit(0);
