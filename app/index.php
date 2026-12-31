<?php

declare(strict_types=1);

// Secret Santa front controller (santa.example.org)

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('UTC'); // SQLite CURRENT_TIMESTAMP is UTC; templates convert to Europe/Riga

require __DIR__ . '/vendor/autoload.php';

use Santa\App;
use Santa\Config;
use Santa\Db;
use Santa\Mailer;
use Santa\Repo;

try {
    $config = Config::load(__DIR__);
    ini_set('error_log', $config->dataDir . '/error.log'); // readable over FTPS, outside the web root
    $repo = new Repo(Db::connect($config->dataDir . '/santa.sqlite'));
    (new App($config, $repo, new Mailer($config), __DIR__))->run();
} catch (Throwable $e) {
    error_log('santa: ' . $e::class . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Secret Santa</title><body style="font:16px/1.5 monospace;background:#2b2a27;color:#efeae0;display:grid;place-items:center;min-height:100vh;margin:0">'
        . '<p>Something went wrong. Please try again later.</p>';
}
