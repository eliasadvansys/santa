<?php

declare(strict_types=1);

namespace Santa\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Santa\Db;
use Santa\Repo;

final class PrivateGroupsTest extends TestCase
{
    private PDO $db;
    private Repo $repo;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        Db::migrate($this->db);
        $this->repo = new Repo($this->db);
    }

    public function testUpgradeDoesNotGrantAdministratorAccessByLogin(): void
    {
        // Seed the pre-role account and reset tables using DDL supported by the hosting SQLite.
        $this->db->exec(<<<'SQL'
            DROP TABLE password_resets;
            DROP TABLE users;
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT, login TEXT NOT NULL UNIQUE COLLATE NOCASE,
                email TEXT UNIQUE COLLATE NOCASE, password_hash TEXT NOT NULL, name TEXT NOT NULL,
                lang TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                pending INTEGER NOT NULL DEFAULT 0, organizer INTEGER NOT NULL DEFAULT 0, seen_release TEXT
            );
            CREATE TABLE password_resets (
                token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                expires_at INTEGER NOT NULL
            );
            PRAGMA user_version = 0;
            SQL);
        $id = $this->repo->createUser('legacy-owner', null, 'password1', 'Owner', 'en');
        $other = $this->repo->createUser('organiser', null, 'password2', 'Other', 'en');
        $family = $this->repo->createGroup($other, 'Family', null, null, null, 'Other');
        $member = $this->repo->createUser('member', null, 'password3', 'Member', 'en');
        $this->repo->join($family, $member, 'Member');
        $this->db->exec("UPDATE members SET joined_at = datetime('now', '-5 days')");
        $legacy = $this->db->prepare('INSERT INTO password_resets (token_hash, user_id, expires_at) VALUES (?, ?, ?)');
        $legacy->execute([hash('sha256', 'owner-link'), $member, time() + 2 * 86400]);
        $legacy->execute([hash('sha256', 'mail-invite'), $member, time() + 6 * 86400]);
        $legacy->execute([hash('sha256', 'unknown-issuer'), $id, time() + 3600]);
        Db::migrate($this->db);
        self::assertSame(0, $this->repo->userById($id)['super_admin']);
        self::assertSame(0, $this->repo->userById($other)['super_admin']);
        self::assertNull($this->repo->userByReset('owner-link'));
        self::assertNull($this->repo->userByReset('unknown-issuer'));
        $this->repo->createGroup($member, 'Work', null, null, null, 'Member');
        self::assertNull($this->repo->userByReset('owner-link'));
        self::assertSame(0, $this->repo->userByReset('mail-invite')['recovery_owner_id']);

        $this->db->exec("UPDATE users SET login = 'renamed' WHERE id = $id");
        $later = $this->repo->createUser('legacy-owner', null, 'password3', 'Later', 'en');
        Db::migrate($this->db);
        self::assertSame(0, $this->repo->userById($later)['super_admin']);
    }

    public function testOnlyTheGroupOwnerSeesVisitsForActiveAndFormerlyActiveMembers(): void
    {
        $host = $this->repo->createUser('host', null, 'password1', 'Host', 'en');
        $guest = $this->repo->createUser('guest', null, 'password2', 'Guest', 'en');
        $family = $this->repo->createGroup($host, 'Family', null, null, null, 'Parent');
        $work = $this->repo->createGroup($guest, 'Work', null, null, null, 'Colleague');
        $this->repo->join($family, $guest, 'Cousin');
        $member = $this->repo->member($family, $guest)['id'];
        $workMember = $this->repo->member($work, $guest)['id'];
        self::assertNotNull($this->repo->lastVisitsForOwner($work, $guest)[$workMember]);
        // A cross-group write would change this value even if both requests run in the same minute.
        $this->db->exec("UPDATE members SET last_visited_at = '2025-01-01 10:00:00' WHERE id = $workMember");
        $workVisit = $this->repo->lastVisitsForOwner($work, $guest);
        self::assertNull($this->repo->lastVisitsForOwner($family, $host)[$member]);

        $this->repo->recordGroupVisit($family, $guest);
        self::assertNotNull($this->repo->lastVisitsForOwner($family, $host)[$member]);
        self::assertSame($workVisit, $this->repo->lastVisitsForOwner($work, $guest));
        self::assertSame([], $this->repo->lastVisitsForOwner($family, $guest));
        $this->db->exec("UPDATE users SET super_admin = 1 WHERE id = $host");
        self::assertSame([], $this->repo->lastVisitsForOwner($work, $host));
        self::assertArrayNotHasKey('last_visited_at', $this->repo->publicMembers($family)[0]);

        $this->repo->setBlocked($member, true);
        $this->db->exec("UPDATE members SET last_visited_at = '2025-01-01 11:00:00' WHERE id = $member");
        $this->repo->recordGroupVisit($family, $guest);
        self::assertSame('2025-01-01 11:00:00', $this->repo->lastVisitsForOwner($family, $host)[$member]);
        $this->repo->removeMember($family, $member);
        self::assertTrue($this->repo->acceptInvite($this->repo->group($family)['invite_token'], $guest, 'New alias'));
        $newMember = $this->repo->member($family, $guest)['id'];
        $visits = $this->repo->lastVisitsForOwner($family, $host);
        self::assertArrayNotHasKey($member, $visits);
        self::assertNotNull($visits[$newMember]);
        self::assertNotSame('2025-01-01 11:00:00', $visits[$newMember]);
    }

    public function testMemberCreatesAnIndependentGroupAndRetainsFamilyMembership(): void
    {
        $parent = $this->repo->createUser('parent', null, 'password1', 'Parent', 'en');
        $member = $this->repo->createUser('member', null, 'password2', 'Member', 'en');
        $family = $this->repo->createGroup($parent, 'Family', null, null, null, 'Parent');
        self::assertNull($this->repo->currentGroupId($member, $family));
        $this->repo->join($family, $member, 'Member');
        self::assertSame($family, $this->repo->currentGroupId($member, 0));
        self::assertNull($this->repo->issueAdminReset($parent, 'member'));
        $work = $this->repo->createGroup($member, 'Work', null, null, null, 'Member');
        self::assertNull($this->repo->currentGroupId($member, 0));
        self::assertSame($work, $this->repo->currentGroupId($member, $work));
        self::assertEqualsCanonicalizing([$work, $family], array_column($this->repo->groupsOf($member), 'id'));
        self::assertSame([$family], array_column($this->repo->groupsOf($parent), 'id'));
        self::assertNull($this->repo->member($work, $parent));
        self::assertSame($member, $this->repo->group($work)['owner_id']);
        self::assertSame(0, $this->repo->userById($member)['super_admin']);
        self::assertNull($this->repo->issueAdminReset($parent, 'member'));

        $this->db->exec("UPDATE groups_ SET drawn_at = CURRENT_TIMESTAMP, created_at = '2026-10-01 20:40:00' WHERE id = $family");
        $this->db->exec("UPDATE groups_ SET created_at = '2026-12-01 23:15:00' WHERE id = $work");
        self::assertSame([], $this->repo->groupSummaries($parent));
        $this->db->exec("UPDATE users SET super_admin = 1 WHERE id = $parent");
        self::assertSame([
            ['name' => 'Work', 'owner_login' => 'member', 'created_at' => '2026-12-01 23:15:00', 'member_count' => 1, 'drawn' => 0, 'viewer_role' => 'none'],
            ['name' => 'Family', 'owner_login' => 'parent', 'created_at' => '2026-10-01 20:40:00', 'member_count' => 2, 'drawn' => 1, 'viewer_role' => 'admin'],
        ], $this->repo->groupSummaries($parent));
        $this->repo->join($work, $parent, 'Colleague');
        self::assertSame(['member', 'admin'], array_column($this->repo->groupSummaries($parent), 'viewer_role'));
        $this->repo->setBlocked($this->repo->member($work, $parent)['id'], true);
        self::assertSame($family, $this->repo->currentGroupId($parent, $work));
        self::assertSame(['none', 'admin'], array_column($this->repo->groupSummaries($parent), 'viewer_role'));
    }

    public function testGroupOwnerCannotReadClaimedEmailsOrUnlockSharedAccounts(): void
    {
        $owner = $this->repo->createUser('family', null, 'password1', 'Family', 'en');
        $other = $this->repo->createUser('work', null, 'password2', 'Work', 'en');
        $member = $this->repo->createUser('guest', 'guest@example.test', 'password3', 'Guest', 'en');
        $family = $this->repo->createGroup($owner, 'Family', null, null, null, 'Family');
        $work = $this->repo->createGroup($other, 'Work', null, null, null, 'Work');
        $this->repo->join($family, $member, 'Guest');
        $card = $this->repo->memberForEdit($family, $this->repo->member($family, $member)['id'], $owner);
        self::assertArrayNotHasKey('email', $card);
        self::assertArrayNotHasKey('login', $card);
        $this->db->exec("UPDATE users SET login_locked = 1 WHERE id = $member");
        self::assertTrue($this->repo->unlockForOwner($member, $owner));
        $this->repo->join($work, $member, 'Colleague');
        $this->db->exec("UPDATE users SET login_locked = 1, locked_at = 1 WHERE id = $member");
        self::assertFalse($this->repo->unlockForOwner($member, $owner));
        self::assertFalse($this->repo->unlockForOwner($member, $other));
        self::assertFalse($this->repo->isLoginLocked($this->repo->userById($member)));
    }

    public function testPersonalRecoveryStillWorksOnceAfterJoiningAnotherGroup(): void
    {
        $a = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $member = $this->repo->createUser('member', null, 'password2', 'Member', 'en');
        $family = $this->repo->createGroup($a, 'Family', null, null, null, 'Owner');
        $work = $this->repo->createGroup($a, 'Work', null, null, null, 'Owner');
        $this->repo->join($family, $member, 'Member');
        $this->repo->updateProfile($member, 'Member', 'member@example.test');
        $personal = $this->repo->createEmailReset($member, 'member@example.test');
        $this->repo->join($work, $member, 'Member');
        self::assertSame($member, $this->repo->resetPassword($personal, 'newpassword', '')['id']);
        self::assertNull($this->repo->userByReset($personal));
    }

    public function testReplacingLinksRevokesOnlyThisGroupsOutstandingInvitations(): void
    {
        $owner = $this->repo->createUser('owner', null, 'password1', 'Profile name', 'en');
        $member = $this->repo->createUser('member', 'member@example.test', 'password2', 'Member', 'en');
        $family = $this->repo->createGroup($owner, 'Family', null, null, null, 'Family alias');
        $work = $this->repo->createGroup($owner, 'Work', null, null, null, 'Office alias');
        $old = $this->repo->group($family)['invite_token'];
        $other = $this->repo->group($work)['invite_token'];
        $personal = $this->repo->personalInvite($family, 'member@example.test');
        self::assertSame('Family alias', $this->repo->groupByInvite($old)['organizer_name']);
        self::assertNull($this->repo->member($family, $member));
        self::assertFalse($this->repo->rotateInvite($family, $member, $old));
        self::assertTrue($this->repo->rotateInvite($family, $owner, $old));
        self::assertFalse($this->repo->rotateInvite($family, $owner, $old));
        self::assertNull($this->repo->groupByInvite($personal));
        self::assertFalse($this->repo->acceptInvite($old, $member, 'Old form'));
        $form = ['login' => 'newuser', 'name' => 'New', 'email' => ''];
        self::assertNull($this->repo->registerWithInvite($old, $form, 'password3', 'en'));
        self::assertNull($this->repo->userByLogin('newuser'));
        self::assertTrue($this->repo->acceptInvite($other, $member, 'Colleague'));
        $new = $this->repo->group($family)['invite_token'];
        self::assertTrue($this->repo->acceptInvite($new, $member, 'Cousin'));
        self::assertFalse($this->repo->acceptInvite($new, $member, 'Duplicate'));
        self::assertTrue($this->repo->rotateInvite($family, $owner, $new));
        self::assertSame('Cousin', $this->repo->member($family, $member)['display_name']);
        self::assertSame('Colleague', $this->repo->member($work, $member)['display_name']);
    }

    public function testInboxRequiresMailboxProofAndOnlyTheRecipientCanRespond(): void
    {
        $owner = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $work = $this->repo->createGroup($owner, 'Office', null, null, null, 'Office host');
        $family = $this->repo->createGroup($owner, 'Family', null, null, null, 'Family host');
        $email = 'guest@example.test';
        $first = $this->repo->personalInvite($work, $email);
        $guest = $this->repo->createUser('guest', $email, 'password2', 'Guest', 'en');
        self::assertSame($guest, $this->repo->groupByInvite($first)['invited_user']);
        self::assertSame([], $this->repo->pendingInvitations($guest));
        $second = $this->repo->personalInvite($work, $email);
        $proof = $this->repo->personalInvite($family, strtoupper($email));
        self::assertFalse($this->repo->acceptInvite($proof, $owner, 'Wrong account'));
        self::assertSame([], $this->repo->pendingInvitations($guest));
        self::assertTrue($this->repo->acceptInvite($proof, $guest, 'Cousin'));
        $inbox = $this->repo->pendingInvitations($guest);
        self::assertSame(['Office'], array_column($inbox, 'name'));
        self::assertSame('Office host', $inbox[0]['organizer_name']);
        $ref = $inbox[0]['reference'];
        self::assertNull($this->repo->groupByInvite($ref));
        self::assertNull($this->repo->groupByInvite($ref, $owner));
        self::assertFalse($this->repo->declineInvitation($ref, $owner));
        self::assertNull($this->repo->member($work, $guest));
        self::assertTrue($this->repo->declineInvitation($ref, $guest));
        self::assertNull($this->repo->groupByInvite($first));
        self::assertNull($this->repo->groupByInvite($second));

        $this->repo->personalInvite($work, $email);
        $ref = $this->repo->pendingInvitations($guest)[0]['reference'];
        self::assertTrue($this->repo->acceptInvite($ref, $guest, 'Colleague', true));
        self::assertFalse($this->repo->acceptInvite($ref, $guest, 'Duplicate', true));
        self::assertSame('Colleague', $this->repo->member($work, $guest)['display_name']);
        self::assertSame('Cousin', $this->repo->member($family, $guest)['display_name']);
        self::assertSame([], $this->repo->pendingInvitations($guest));
    }

    public function testVerifiedInboxCannotFollowTheAccountToANewMailbox(): void
    {
        $email = 'guest@example.test';
        $owner = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $work = $this->repo->createGroup($owner, 'Office', null, null, null, 'Host');
        $guest = $this->repo->createUser('guest', $email, 'password2', 'Guest', 'en');
        $mail = $this->repo->personalInvite($work, $email);
        $reset = $this->repo->createEmailReset($guest, $email);
        $this->repo->resetPassword($reset, 'newpassword', '');
        $ref = $this->repo->pendingInvitations($guest)[0]['reference'];
        $this->repo->updateProfile($guest, 'Guest', 'changed@example.test');
        self::assertSame(0, $this->repo->userById($guest)['email_verified']);
        self::assertSame([], $this->repo->pendingInvitations($guest));
        self::assertNull($this->repo->groupByInvite($mail));
        self::assertFalse($this->repo->acceptInvite($ref, $guest, 'Guest', true));
        $shared = $this->repo->group($work)['invite_token'];
        $form = ['login' => 'different', 'name' => 'Guest', 'email' => 'CHANGED@example.test'];
        self::assertNull($this->repo->registerWithInvite($shared, $form, 'password2', 'en'));
        self::assertSame($guest, $this->repo->userByLoginOrEmail($form['email'])['id']);
        self::assertNull($this->repo->member($work, $guest));
    }

    public function testPersonalInvitationsRequireConsentAndExpire(): void
    {
        $owner = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $other = $this->repo->createUser('other', 'other@example.test', 'password2', 'Other', 'en');
        $gid = $this->repo->createGroup($owner, 'Family', null, null, null, 'Owner');
        $this->repo->setRegistrationOpen($gid, false);
        self::assertFalse($this->repo->acceptInvite($this->repo->group($gid)['invite_token'], $other, 'Other'));
        $personal = $this->repo->personalInvite($gid, 'new@example.test');
        $form = ['login' => 'guest', 'name' => 'Profile name', 'email' => ''];
        $guest = $this->repo->registerWithInvite($personal, $form, 'password3', 'en');
        self::assertNotNull($guest);
        self::assertNull($this->repo->member($gid, $guest));
        self::assertFalse($this->repo->acceptInvite($personal, $other, 'Someone else'));
        self::assertTrue($this->repo->acceptInvite($personal, $guest, 'Gift alias'));
        self::assertSame('Gift alias', $this->repo->member($gid, $guest)['display_name']);
        self::assertNull($this->repo->groupByInvite($personal));
        $expired = $this->repo->personalInvite($gid, 'other@example.test');
        $this->db->exec('UPDATE group_invitations SET expires_at = 0');
        self::assertFalse($this->repo->acceptInvite($expired, $other, 'Too late'));
        $beforeDraw = $this->repo->personalInvite($gid, 'other@example.test');
        $this->db->exec('UPDATE groups_ SET drawn_at = CURRENT_TIMESTAMP');
        self::assertFalse($this->repo->acceptInvite($beforeDraw, $other, 'After draw'));
    }

    public function testInvitationAcceptedWhileDrawingRequiresANewRoster(): void
    {
        $owner = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $gid = $this->repo->createGroup($owner, 'Family', null, null, null, 'Owner');
        $token = $this->repo->group($gid)['invite_token'];
        foreach (['Alice', 'Bob'] as $name) {
            $id = $this->repo->createUser($name, null, 'password2', $name, 'en');
            $this->repo->acceptInvite($token, $id, $name);
        }
        $pairs = \Santa\Draw::assign(array_column($this->repo->publicMembers($gid), 'id'));
        $id = $this->repo->createUser('latecomer', null, 'password3', 'Latecomer', 'en');
        self::assertTrue($this->repo->acceptInvite($token, $id, 'Latecomer'));
        self::assertFalse($this->repo->saveDraw($gid, $pairs));
        self::assertNull($this->repo->group($gid)['drawn_at']);
    }

    public function testAssistedResetRequiresTheSiteRoleAtIssueAndConsumption(): void
    {
        $site = $this->repo->createUser('site', null, 'password1', 'Site', 'en');
        $this->db->exec("UPDATE users SET super_admin = 1 WHERE id = $site");
        $owner = $this->repo->createUser('owner', null, 'password2', 'Owner', 'en');
        $guest = $this->repo->createUser('guest', null, 'password3', 'Guest', 'en');
        $group = $this->repo->createGroup($owner, 'Family', null, null, null, 'Host');
        $this->repo->join($group, $guest, 'Cousin');
        $this->repo->updateProfile($guest, 'Guest', 'guest@example.test');
        $personal = $this->repo->createEmailReset($guest, 'guest@example.test');
        self::assertNull($this->repo->issueAdminReset($owner, 'guest'));
        self::assertNotNull($this->repo->userByReset($personal));
        self::assertNull($this->repo->issueAdminReset($site, 'site'));
        self::assertNull($this->repo->issueAdminReset($site, 'unknown'));
        $reset = $this->repo->issueAdminReset($site, 'guest')['token'];
        self::assertNull($this->repo->userByReset($personal));
        self::assertNull($this->repo->member($group, $site));
        $this->db->exec("UPDATE users SET super_admin = 0 WHERE id = $site");
        self::assertNull($this->repo->resetPassword($reset, 'newpassword', ''));
        $this->db->exec("UPDATE users SET super_admin = 1 WHERE id = $site");
        $this->repo->updateProfile($guest, 'Guest', 'changed@example.test');
        self::assertNull($this->repo->userByReset($reset));
        self::assertNull($this->repo->createEmailReset($guest, 'guest@example.test'));
        $valid = $this->repo->issueAdminReset($site, 'guest')['token'];
        self::assertSame($guest, $this->repo->resetPassword($valid, 'newpassword', '')['id']);
        self::assertNull($this->repo->userByReset($valid));
    }

    public function testIndependentDrawsForTheSamePeopleAndOwner(): void
    {
        $ids = [];
        foreach (['Host', 'Alice', 'Bob'] as $name) {
            $ids[] = $this->repo->createUser($name, null, 'password1', $name, 'en');
        }
        foreach (['Family', 'Work'] as $label) {
            $group = $this->repo->createGroup($ids[0], $label, null, null, null, "Host $label");
            foreach (array_slice($ids, 1) as $uid) {
                $this->repo->join($group, $uid, "$label $uid");
            }
            $roster = array_column($this->repo->publicMembers($group), 'id');
            foreach ($roster as $mid) {
                $this->repo->saveWish($mid, "$label wish", false);
            }
            [$host, $alice, $bob] = $roster;
            $pairs = $label === 'Family' ? [$host => $alice, $alice => $bob, $bob => $host]
                : [$host => $bob, $bob => $alice, $alice => $host];
            self::assertTrue($this->repo->saveDraw($group, $pairs));
            self::assertTrue($this->repo->askQuestion($group, $alice, $pairs[$alice], "$label question"));
            $questions = $this->repo->questionsFor($pairs[$alice]);
            self::assertSame(["$label question"], array_column($questions, 'question'));
            self::assertSame($alice, $this->repo->answerQuestion($questions[0]['id'], $pairs[$alice], "$label answer"));
            self::assertSame("$label wish", $this->repo->recipientOf($this->repo->member($group, $ids[1]))['wish']);
            $groups[$label] = $group;
        }
        $family = $groups['Family'];
        $work = $groups['Work'];
        $familyAlice = $this->repo->member($family, $ids[1])['id'];
        $officeAlice = $this->repo->member($work, $ids[1])['id'];
        $this->repo->setGiftBought($familyAlice, true);
        self::assertSame(['bought' => 0, 'total' => 3], $this->repo->giftProgress($work));
        self::assertFalse($this->repo->askQuestion($family, $familyAlice, $officeAlice, 'Mismatched membership'));
        self::assertNull($this->repo->memberWithUser($family, $officeAlice));
        $this->repo->setBlocked($familyAlice, true);
        self::assertNull($this->repo->memberWithUser($family, $familyAlice));
        self::assertSame([], $this->repo->questionsAskedBy($familyAlice));
        $this->repo->resetDraw($family);
        $this->repo->deleteGroup($family);
        self::assertSame(['Work answer'], array_column($this->repo->questionsAskedBy($officeAlice), 'answer'));
        self::assertSame('Work wish', $this->repo->member($work, $ids[1])['wish']);
        self::assertSame(0, $this->repo->member($work, $ids[1])['blocked']);
        $next = $this->repo->createGroup($ids[0], 'Next', null, null, null, 'New host');
        self::assertGreaterThan($work, $next);
    }

    public function testDeletingTheOnlyGroupPreservesAnInvitationToAnother(): void
    {
        $owner = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $member = $this->repo->createUser('guest', 'guest@example.test', 'password2', 'Guest', 'en');
        $old = $this->repo->createGroup($owner, 'Family', null, null, null, 'Host');
        $next = $this->repo->createGroup($owner, 'Office', null, null, null, 'Colleague');
        $this->repo->join($old, $member, 'Cousin');
        $token = $this->repo->personalInvite($next, 'guest@example.test');
        $this->repo->deleteGroup($old);
        self::assertTrue($this->repo->acceptInvite($token, $member, 'Office guest'));
        self::assertSame('Office guest', $this->repo->member($next, $member)['display_name']);
    }

    public function testUpgradeReservesDeletedLegacyUrlsEvenWithAnEmptyGroupTable(): void
    {
        $this->db->exec('DROP TABLE groups_');
        $this->db->exec('CREATE TABLE groups_ (id INTEGER PRIMARY KEY, name TEXT, owner_id INTEGER, invite_token TEXT, created_at TEXT, drawn_at TEXT)');
        $this->db->exec('PRAGMA user_version = 1');
        Db::migrate($this->db);
        $owner = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $id = $this->repo->createGroup($owner, 'New group', null, null, null, 'Host');
        self::assertGreaterThan(4294967296, $id);
        self::assertSame([], $this->db->query('PRAGMA foreign_key_check')->fetchAll());
        self::assertSame(1, $this->db->query('PRAGMA foreign_keys')->fetchColumn());
        Db::migrate($this->db);
        self::assertSame('New group', $this->repo->group($id)['name']);
    }

    public function testArchivedContactStaysWithTheOriginalMembership(): void
    {
        $owner = $this->repo->createUser('owner', null, 'password1', 'Owner', 'en');
        $user = $this->repo->createUser('user', null, 'password2', 'User', 'en');
        $family = $this->repo->createGroup($owner, 'Family', null, null, null, 'Family owner');
        $work = $this->repo->createGroup($owner, 'Work', null, null, null, 'Work owner');
        $this->repo->join($family, $user, 'Cousin');
        $this->repo->join($work, $user, 'Colleague');
        $this->repo->sendContact($family, $user, 'other', 'Private family question');
        $this->repo->sendContact($work, $user, 'other', 'Private work question');
        $message = $this->repo->contactsForOwner($owner, $family)[0]['id'];
        $member = $this->repo->member($family, $user)['id'];
        $this->repo->setBlocked($member, true);
        self::assertNull($this->repo->answerContact($message, $owner, $family, 'Reply'));
        self::assertSame(0, $this->repo->unansweredForOwner($owner, $family));
        self::assertSame(1, $this->repo->unansweredForOwner($owner, $work));
        $this->repo->removeMember($family, $member);
        $this->repo->join($family, $user, 'New local identity');
        self::assertSame([], $this->repo->contactsBy($user, $family));
        self::assertSame('Private work question', $this->repo->contactsBy($user, $work)[0]['message']);
        $this->repo->removeMember($family, $this->repo->member($family, $user)['id']);
        $this->repo->deleteGroup($work);
        self::assertNull($this->repo->userById($user));
        $archive = $this->repo->contactsForOwner($owner, $family)[0];
        self::assertSame('Private family question', $archive['message']);
        self::assertSame('Cousin', $archive['from_name']);
        self::assertSame(0, $archive['can_reply']);
        self::assertNull($archive['user_id']);
    }
}
