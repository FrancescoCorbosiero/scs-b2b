#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Controllo dei siti collegati all'API catalogo (docs/10): manda un'email
 * all'admin quando un sito smette di leggere il listino e quando riprende
 * (SiteAlertMailer). Lo lancia il sidecar cron ogni SITE_CHECK_INTERVAL
 * secondi (default 600). Idempotente: una email per cambio di stato.
 *
 * Exit code: 0 = ok, 1 = errore.
 */

use App\Repository\ApiClientRepository;
use App\Repository\LinkedSiteRepository;
use App\Repository\SettingsRepository;
use App\Service\LinkedSiteService;
use App\Service\SiteAlertMailer;
use App\Support\Config;
use App\Support\Db;
use App\Support\SmtpMailer;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
if (is_file($root . '/.env')) {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
}
$config = Config::fromEnv($root);
date_default_timezone_set($config->str('APP_TIMEZONE', 'Europe/Rome'));

$logger = new Logger('sites');
$logger->pushHandler(new StreamHandler($root . '/logs/sync.log'));

try {
    $pdo = Db::connectWithRetry($config, 10);
    $sites = new LinkedSiteRepository($pdo);
    $linkedSites = new LinkedSiteService($sites, new ApiClientRepository($pdo), new SettingsRepository($pdo), $config);
    $emails = (new SiteAlertMailer($sites, $linkedSites, new SmtpMailer($config), $config, $logger))->checkAll();
    if ($emails > 0) {
        echo '[sites] ' . date('c') . " avvisi email: {$emails}\n";
    }
    exit(0);
} catch (\Throwable $e) {
    $logger->error('Controllo siti collegati fallito', ['error' => $e->getMessage()]);
    fwrite(STDERR, '[sites] errore: ' . $e->getMessage() . "\n");
    exit(1);
}
