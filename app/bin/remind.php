<?php

declare(strict_types=1);

/*
 * Daily reminder: three days before a group's exchange date, members who have not
 * marked their gift as bought get a letter (only members with an email, only after the draw, once per
 * group). Run from cron, never from the web (the folder is denied in .htaccess and this checks the SAPI):
 *
 *   php app/bin/remind.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Europe/Riga');
require dirname(__DIR__) . '/vendor/autoload.php';

use Santa\Config;
use Santa\Db;
use Santa\I18n;
use Santa\Mailer;

$config = Config::load(dirname(__DIR__));
ini_set('error_log', $config->dataDir . '/error.log');
$pdo = Db::connect($config->dataDir . '/santa.sqlite');
$mailer = new Mailer($config);
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$day = (new DateTimeImmutable('today'))->modify('+3 days')->format('Y-m-d');

// up to three days ahead: a missed cron day or a late draw still gets its reminder (once)
$groups = $pdo->prepare('SELECT * FROM groups_ WHERE exchange_date BETWEEN ? AND ? AND drawn_at IS NOT NULL AND reminder_sent_at IS NULL');
$groups->execute([$today, $day]);
$sent = 0;
foreach ($groups->fetchAll() as $group) {
    $members = $pdo->prepare(
        'SELECT u.email, u.lang FROM members m JOIN users u ON u.id = m.user_id
         WHERE m.group_id = ? AND m.blocked = 0 AND m.gift_bought = 0 AND m.recipient_member_id IS NOT NULL AND u.email IS NOT NULL'
    );
    $members->execute([$group['id']]);
    $eligible = $members->fetchAll();
    $groupSent = 0;
    foreach ($eligible as $m) {
        $lang = $m['lang'] ?: 'ru';
        $params = [
            'group' => $group['name'],
            'date' => (new DateTimeImmutable($group['exchange_date']))->format('d.m.Y'),
            'link' => $config->baseUrl() . '/g/' . $group['id'],
        ];
        $body = I18n::t($lang, 'mail.reminder.body', $params) . "\n\n— Secret Santa · " . $config->baseUrl();
        $groupSent += $mailer->send($m['email'], I18n::t($lang, 'mail.reminder.subject', $params), $body) ? 1 : 0;
    }
    $sent += $groupSent;
    if ($eligible && $groupSent === 0) {
        continue; // mail is down: try again on the next run
    }
    $pdo->prepare('UPDATE groups_ SET reminder_sent_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$group['id']]);
    $pdo->prepare('INSERT INTO events (group_id, type) VALUES (?, ?)')->execute([$group['id'], 'reminder_3days']);
}
echo "santa reminders for $day: $sent letter(s)\n";
