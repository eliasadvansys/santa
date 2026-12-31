<?php

declare(strict_types=1);

namespace Santa\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Santa\Db;
use Santa\Draw;
use Santa\Releases;
use Santa\Repo;

final class DrawTest extends TestCase
{
    /** @return iterable<array{int}> */
    public static function sizes(): iterable
    {
        foreach ([3, 4, 5, 8, 13] as $n) {
            yield "$n members" => [$n];
        }
    }

    #[DataProvider('sizes')]
    public function testEveryoneGivesAndReceivesOnceAndNeverThemselves(int $n): void
    {
        $ids = range(10, 9 + $n);
        for ($run = 0; $run < 200; $run++) {
            $pairs = Draw::assign($ids);
            self::assertSame($ids, array_keys(array_sort($pairs)));
            $recipients = array_values($pairs);
            sort($recipients);
            self::assertSame($ids, $recipients, 'everyone receives exactly once');
            foreach ($pairs as $giver => $recipient) {
                self::assertNotSame($giver, $recipient, 'nobody draws themselves');
            }
        }
    }

    public function testRefusesFewerThanThreeMembers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Draw::assign([1, 2]);
    }

    public function testPublicMemberListNeverCarriesWishesOrPairs(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        Db::migrate($pdo);
        $repo = new Repo($pdo);
        $owner = $repo->createUser('a', 'a@example.test', 'password1', 'A', 'en');
        $gid = $repo->createGroup($owner, 'G', 50, 70, null, 'A');
        foreach (['b', 'c'] as $x) {
            $repo->join($gid, $repo->createUser("u$x", "$x@example.test", 'password1', $x, 'en'), $x);
        }
        foreach ($repo->publicMembers($gid) as $m) {
            $repo->saveWish($m['id'], 'secret wish', false);
        }
        $repo->saveDraw($gid, Draw::assign(array_column($repo->publicMembers($gid), 'id')));

        foreach ($repo->publicMembers($gid) as $m) {
            self::assertSame(['id', 'user_id', 'display_name', 'ready', 'blocked', 'login_locked'], array_keys($m));
        }
        foreach ($repo->events($gid) as $e) {
            self::assertStringNotContainsString('secret wish', implode(' ', $e));
        }
    }

    public function testDeletingFreesTheEmailForAFreshSignUp(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        Db::migrate($pdo);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $repo = new Repo($pdo);
        $admin = $repo->createUser('admin', 'admin@example.test', 'password1', 'Admin', 'en');
        $repo->setOrganizer($admin);
        $gid = $repo->createGroup($admin, 'G', null, null, null, 'Admin');
        $ids = [];
        foreach (['b', 'c', 'd'] as $x) {
            $ids[$x] = $repo->createUser("u$x", "$x@example.test", 'password1', $x, 'en');
            $repo->join($gid, $ids[$x], $x);
        }
        $other = $repo->createGroup($admin, 'Other', null, null, null, 'Admin');
        $repo->join($other, $ids['d'], 'd');

        $b = $repo->member($gid, $ids['b']);
        $repo->removeMember($gid, (int) $b['id']);
        self::assertNull($repo->userByEmail('b@example.test'), 'a member with no other group is gone');

        foreach ($repo->publicMembers($gid) as $m) {
            $repo->saveWish($m['id'], 'w', false);
        }
        $repo->saveDraw($gid, Draw::assign(array_column($repo->publicMembers($gid), 'id')));
        $repo->deleteGroup($gid);
        self::assertNull($repo->group($gid));
        self::assertNull($repo->userByEmail('c@example.test'), 'deleting a drawn group frees its accounts');
        self::assertNotNull($repo->userByEmail('d@example.test'), 'an account still in another group stays');
        self::assertNotNull($repo->userByEmail('admin@example.test'), 'the organiser stays');

        // even an admin who is not (or no longer) an organiser keeps the account
        $plain = $repo->createUser('plainadmin', null, 'password1', 'Plain', 'en');
        $g = $repo->createGroup($plain, 'Plain group', null, null, null, 'Plain');
        $repo->deleteGroup($g);
        self::assertNotNull($repo->userById($plain), 'deleting a group never deletes its admin');
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM events WHERE group_id = $gid")->fetchColumn());
    }

    public function testEmailIsOptionalAndProfileChangesPreserveGroupNames(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        Db::migrate($pdo);
        $repo = new Repo($pdo);
        $a = $repo->createUser('granny', null, 'password1', 'Granny', 'ru');
        $b = $repo->createUser('grandpa', null, 'password1', 'Grandpa', 'ru');
        self::assertNotSame($a, $b, 'several accounts without email');
        self::assertSame($a, (int) $repo->userByLogin('GRANNY')['id'], 'logins are case-insensitive');
        self::assertNull($repo->userByEmail(''));

        $g1 = $repo->createGroup($b, 'One', null, null, null, 'Grandpa');
        $g2 = $repo->createGroup($b, 'Two', null, null, null, 'Grandpa');
        $repo->join($g1, $a, 'Granny');
        $repo->join($g2, $a, 'Granny');
        $repo->renameMember($repo->member($g1, $a)['id'], 'Family nickname');
        $repo->updateProfile($a, 'Babushka', 'b@example.test');
        self::assertSame('Family nickname', $repo->member($g1, $a)['display_name']);
        self::assertSame('Granny', $repo->member($g2, $a)['display_name']);
        self::assertSame('granny', $repo->userById($a)['login'], 'the login never changes');
    }

    public function testFiveWrongPasswordsLockUntilUnlocked(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        Db::migrate($pdo);
        $repo = new Repo($pdo);
        $u = $repo->createUser('ivan', null, 'password1', 'Ivan', 'ru');
        for ($i = 1; $i < Repo::MAX_FAILED_LOGINS; $i++) {
            self::assertFalse($repo->recordFailedLogin($u));
        }
        self::assertTrue($repo->recordFailedLogin($u), 'the fifth wrong password locks');
        self::assertSame(1, (int) $repo->userById($u)['login_locked']);
        self::assertFalse($repo->recordFailedLogin($u), 'already locked: no second lock event');
        $repo->clearFailedLogins($u);
        self::assertSame(0, (int) $repo->userById($u)['login_locked']);
        self::assertSame(0, (int) $repo->userById($u)['failed_logins']);
        for ($i = 0; $i < Repo::MAX_FAILED_LOGINS; $i++) {
            $repo->recordFailedLogin($u);
        }
        $repo->setPassword($u, 'password2');
        self::assertSame(0, (int) $repo->userById($u)['login_locked'], 'a new password lifts the lock');
    }

    public function testQuestionsStayAnonymousAndResetWithTheDraw(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        Db::migrate($pdo);
        $repo = new Repo($pdo);
        $admin = $repo->createUser('qa', null, 'password1', 'A', 'en');
        $gid = $repo->createGroup($admin, 'G', null, null, null, 'A');
        foreach (['qb', 'qc'] as $l) {
            $repo->join($gid, $repo->createUser($l, null, 'password1', $l, 'en'), $l);
        }
        foreach ($repo->publicMembers($gid) as $m) {
            $repo->saveWish($m['id'], 'w', false);
        }
        $repo->saveDraw($gid, Draw::assign(array_column($repo->publicMembers($gid), 'id')));
        $giver = $repo->member($gid, $admin);
        $repo->askQuestion($gid, (int) $giver['id'], (int) $giver['recipient_member_id'], 'size?');
        $repo->setGiftBought((int) $giver['id'], true);

        $inbox = $repo->questionsFor((int) $giver['recipient_member_id']);
        self::assertCount(1, $inbox);
        self::assertSame(['id', 'question', 'answer', 'created_at'], array_keys($inbox[0]), 'the recipient never gets the asker');
        self::assertSame((int) $giver['id'], $repo->answerQuestion((int) $inbox[0]['id'], (int) $giver['recipient_member_id'], 'M'));
        self::assertNull($repo->answerQuestion((int) $inbox[0]['id'], (int) $giver['id'], 'not mine'), 'only the recipient answers');
        self::assertSame(['bought' => 1, 'total' => 3], $repo->giftProgress($gid));

        $repo->resetDraw($gid);
        self::assertSame([], $repo->questionsFor((int) $giver['recipient_member_id']));
        self::assertSame(0, (int) $repo->member($gid, $admin)['gift_bought']);
    }

    public function testOrganiserLockLiftsAfterFifteenMinutesAndDrawIsClaimedOnce(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        Db::migrate($pdo);
        $repo = new Repo($pdo);
        $org = $repo->createUser('org', null, 'password1', 'O', 'en');
        $repo->setOrganizer($org);
        $mem = $repo->createUser('mem', null, 'password1', 'M', 'en');
        foreach ([$org, $mem] as $u) {
            for ($i = 0; $i < Repo::MAX_FAILED_LOGINS; $i++) {
                $repo->recordFailedLogin($u);
            }
        }
        self::assertTrue($repo->isLoginLocked($repo->userById($org)));
        $pdo->exec('UPDATE users SET locked_at = locked_at - 16 * 60');
        self::assertFalse($repo->isLoginLocked($repo->userById($org)), 'an organiser is free again after 15 minutes');
        self::assertFalse($repo->isLoginLocked($repo->userById($mem)), 'an account without a group can recover');

        $gid = $repo->createGroup($org, 'G', null, null, null, 'O');
        foreach (['d1', 'd2'] as $l) {
            $repo->join($gid, $repo->createUser($l, null, 'password1', $l, 'en'), $l);
        }
        $ids = array_column($repo->publicMembers($gid), 'id');
        self::assertTrue($repo->saveDraw($gid, Draw::assign($ids)));
        $first = array_column($repo->pdo->query("SELECT id, recipient_member_id FROM members WHERE group_id = $gid")->fetchAll(), 'recipient_member_id', 'id');
        self::assertFalse($repo->saveDraw($gid, Draw::assign($ids)), 'a second draw cannot overwrite the first');
        $after = array_column($repo->pdo->query("SELECT id, recipient_member_id FROM members WHERE group_id = $gid")->fetchAll(), 'recipient_member_id', 'id');
        self::assertSame($first, $after);
    }

    public function testOnlyTheGroupAdminReadsAndAnswersContactMessages(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        Db::migrate($pdo);
        $repo = new Repo($pdo);
        $admin = $repo->createUser('cadm', null, 'password1', 'Admin', 'en');
        $other = $repo->createUser('cother', null, 'password1', 'Other', 'en');
        $gid = $repo->createGroup($admin, 'G', null, null, null, 'Admin');
        $repo->createGroup($other, 'H', null, null, null, 'Other');
        $m = $repo->createUser('cmem', null, 'password1', 'Mem', 'en');
        $repo->join($gid, $m, 'Mem');
        $another = $repo->createGroup($admin, 'Work', null, null, null, 'Admin');
        $repo->join($another, $m, 'Colleague');
        $repo->sendContact($another, $m, 'rules', 'Office budget?');
        $repo->sendContact($gid, $m, 'rules', 'What budget?');
        self::assertSame(['Office budget?'], array_column($repo->contactsBy($m, $another), 'message'));
        self::assertSame(['Colleague'], array_column($repo->contactsForOwner($admin, $another), 'from_name'));
        self::assertCount(1, $repo->contactsForOwner($admin, $gid));

        self::assertSame(1, $repo->unansweredForOwner($admin, $gid));
        self::assertSame(0, $repo->unansweredForOwner($other, $gid));
        self::assertSame([], $repo->contactsForOwner($other, $gid), 'another admin sees nothing');
        $msg = $repo->contactsForOwner($admin, $gid)[0];
        self::assertSame('Mem', $msg['from_name']);
        self::assertNull($repo->answerContact((int) $msg['id'], $admin, $another, 'Wrong group'));
        self::assertNull($repo->answerContact((int) $msg['id'], $other, $gid, 'invalid'), 'another admin cannot answer');
        self::assertSame($m, (int) $repo->answerContact((int) $msg['id'], $admin, $gid, '50 €')['id']);
        self::assertSame('50 €', $repo->contactsBy($m, $gid)[0]['answer']);
        self::assertSame(0, $repo->unansweredForOwner($admin, $gid));
    }

    public function testReleaseNoticeShowsOnceAndNeverToNewAccounts(): void
    {
        $pdo = new PDO('sqlite::memory:');
        Db::migrate($pdo);
        $repo = new Repo($pdo);
        // an account from before 0.2.0 has no seen_release yet
        $pdo->exec("INSERT INTO users (login, password_hash, name) VALUES ('old', 'x', 'Old')");
        $old = (int) $pdo->lastInsertId();
        self::assertSame(['0.3.0', '0.2.0'], array_column(Releases::unseen($repo->userById($old)['seen_release']), 'version'));
        self::assertSame(['0.3.0'], array_column(Releases::unseen('0.2.1'), 'version'));
        $repo->markReleaseSeen($old);
        self::assertSame([], Releases::unseen($repo->userById($old)['seen_release']));

        $new = $repo->createUser('fresh', null, 'secret123', 'Fresh', 'ru');
        self::assertSame([], Releases::unseen($repo->userById($new)['seen_release']));
        $pending = $repo->createPendingUser('p@example.com', 'P', 'ru', $new);
        self::assertSame([], Releases::unseen($repo->userById($pending)['seen_release']));

        // every release has notes in every language
        foreach (\Santa\I18n::LANGS as $lang) {
            $t = require __DIR__ . "/../lang/$lang.php";
            foreach (Releases::ALL as $r) {
                self::assertNotEmpty($t['release.' . $r['version']] ?? '', "release {$r['version']} in $lang");
            }
        }
        self::assertSame(Releases::ALL[0]['version'], Releases::current());
    }

    public function testLanguagesHaveTheSameKeys(): void
    {
        $en = require __DIR__ . '/../lang/en.php';
        foreach (\Santa\I18n::LANGS as $lang) {
            $t = require __DIR__ . "/../lang/$lang.php";
            self::assertSame([], array_diff_key($en, $t), "missing in $lang");
            self::assertSame([], array_diff_key($t, $en), "extra in $lang");
            foreach ($en as $key => $text) {
                preg_match_all('/\{[a-z_]+\}/', $text, $want);
                preg_match_all('/\{[a-z_]+\}/', $t[$key], $got);
                sort($want[0]);
                sort($got[0]);
                self::assertSame($want[0], $got[0], "placeholders of $key in $lang");
            }
        }
        self::assertSame('lv', \Santa\I18n::detect(null, 'lv-LV,lv;q=0.9,en;q=0.8'));
        self::assertSame('lt', \Santa\I18n::detect(null, 'lt,en;q=0.5'));
        self::assertSame('ru', \Santa\I18n::detect(null, 'de-DE, ru;q=0.7'));
        self::assertSame('en', \Santa\I18n::detect(null, 'de-DE'));
    }
}

/** @param array<int, int> $a */
function array_sort(array $a): array
{
    ksort($a);

    return $a;
}
