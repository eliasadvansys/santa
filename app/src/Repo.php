<?php

declare(strict_types=1);

namespace Santa;

use PDO;

/** All SQL in one place. Methods that return recipient data are named so their callers stand out. */
final class Repo
{
    public function __construct(public readonly PDO $pdo)
    {
    }

    /** @return array<string, mixed>|null */
    private function one(string $sql, array $args): ?array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        $row = $st->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql, array $args): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);

        return $st->fetchAll();
    }

    private function run(string $sql, array $args): void
    {
        $this->pdo->prepare($sql)->execute($args);
    }

    // users

    public function userById(int $id): ?array
    {
        return $this->one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    public const LOGIN_PATTERN = '/^[A-Za-z0-9]{3,30}$/';

    public function userByEmail(string $email): ?array
    {
        return $email === '' ? null : $this->one('SELECT * FROM users WHERE email = ?', [$email]);
    }

    public function userByLogin(string $login): ?array
    {
        return $this->one('SELECT * FROM users WHERE login = ?', [$login]);
    }

    /** Login form accepts the login or the email. */
    public function userByLoginOrEmail(string $value): ?array
    {
        return str_contains($value, '@') ? $this->userByEmail($value) : $this->userByLogin($value);
    }

    /** $email may be null: such a member sees everything only on the site, no letters. */
    public function createUser(string $login, ?string $email, string $password, string $name, string $lang): int
    {
        $this->run(
            'INSERT INTO users (login, email, password_hash, name, lang, seen_release) VALUES (?, ?, ?, ?, ?, ?)',
            [$login, $email, password_hash($password, PASSWORD_DEFAULT), $name, $lang, Releases::current()]
        );

        return (int) $this->pdo->lastInsertId();
    }

    /** A new account has nothing "new" to be told about: it starts at the current release. */
    public function markReleaseSeen(int $userId): void
    {
        $this->run('UPDATE users SET seen_release = ? WHERE id = ?', [Releases::current(), $userId]);
    }

    /** Profile: default display name and email; the login never changes. */
    public function updateProfile(int $userId, string $name, ?string $email): void
    {
        $this->run('UPDATE users SET name = ?, email = ? WHERE id = ?', [$name, $email, $userId]);
    }

    /** An account created by a group owner: no usable password until the person sets one by the emailed link. */
    public function createPendingUser(string $email, string $name, string $lang, int $ownerId): int
    {
        // placeholder login until the person chooses one on the set-password page
        $this->run(
            'INSERT INTO users (login, email, password_hash, name, lang, pending, created_by, seen_release) VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
            ['pending' . bin2hex(random_bytes(6)), $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $name, $lang, $ownerId, Releases::current()]
        );

        return (int) $this->pdo->lastInsertId();
    }

    public function setPassword(int $userId, string $password): void
    {
        // a new password (own reset link, profile) also lifts a login lock
        $this->run('UPDATE users SET password_hash = ?, pending = 0, failed_logins = 0, login_locked = 0, locked_at = NULL WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $userId]);
        $this->run('DELETE FROM password_resets WHERE user_id = ?', [$userId]);
    }

    public const MAX_FAILED_LOGINS = 5;

    /** Counts a wrong password; returns true when this attempt locked the account. */
    public function recordFailedLogin(int $userId): bool
    {
        $this->run('UPDATE users SET failed_logins = failed_logins + 1 WHERE id = ? AND login_locked = 0', [$userId]);
        $this->run('UPDATE users SET login_locked = 1, locked_at = ? WHERE id = ? AND login_locked = 0 AND failed_logins >= ?', [time(), $userId, self::MAX_FAILED_LOGINS]);

        return $this->pdo->query('SELECT changes()')->fetchColumn() > 0;
    }

    public function clearFailedLogins(int $userId): void
    {
        $this->run('UPDATE users SET failed_logins = 0, login_locked = 0, locked_at = NULL WHERE id = ?', [$userId]);
    }

    /**
     * Is this account locked right now? Members stay locked until an admin unlocks them; an organiser has
     * nobody above, so their lock lifts by itself after 15 minutes.
     */
    public function isLoginLocked(array $user): bool
    {
        if (!$user['login_locked']) {
            return false;
        }
        if ((int) $user['locked_at'] < time() - 15 * 60 && $this->one(
            'SELECT 1 FROM users u WHERE u.id = ? AND (' . self::UNLOCK_OWNER_SQL . ') IS NULL', [$user['id']]
        ) !== null) {
            $this->clearFailedLogins((int) $user['id']);

            return false;
        }

        return true;
    }

    /** Group-local identities for the login event. */
    public function membershipsForLoginEvent(int $userId): array
    {
        return $this->all('SELECT m.group_id, m.display_name FROM members m JOIN groups_ g ON g.id = m.group_id
            JOIN users u ON u.id = m.user_id WHERE u.id = ? AND m.blocked = 0 AND g.owner_id = (' . self::UNLOCK_OWNER_SQL . ')', [$userId]);
    }

    private const UNLOCK_OWNER_SQL = 'SELECT MIN(g.owner_id) FROM members m JOIN groups_ g ON g.id = m.group_id
        WHERE m.user_id = u.id AND u.organizer = 0 AND u.super_admin = 0
          AND NOT EXISTS (SELECT 1 FROM groups_ owned WHERE owned.owner_id = u.id)
        GROUP BY m.user_id HAVING COUNT(*) = 1 AND MAX(m.blocked) = 0';

    public function unlockForOwner(int $userId, int $ownerId): bool
    {
        $st = $this->pdo->prepare('UPDATE users AS u SET failed_logins = 0, login_locked = 0, locked_at = NULL
            WHERE u.id = ? AND u.login_locked = 1 AND (' . self::UNLOCK_OWNER_SQL . ') = CAST(? AS INTEGER)');
        $st->execute([$userId, $ownerId]);

        return $st->rowCount() === 1;
    }

    public function setOrganizer(int $userId): void
    {
        $this->run('UPDATE users SET organizer = 1 WHERE id = ?', [$userId]);
    }

    public function setLang(int $userId, string $lang): void
    {
        $this->run('UPDATE users SET lang = ? WHERE id = ?', [$lang, $userId]);
    }

    /** A reset may be sent only to the same mailbox used when the token is issued. */
    public function createEmailReset(int $userId, string $email): ?string
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $current = $this->one('SELECT id FROM users WHERE id = ? AND email = ?', [$userId, $email]);
            $token = $current === null || $email === '' ? null : $this->storeReset($userId, 3600, 0, $email);
            $this->pdo->exec('COMMIT');
            return $token;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Authorise issuance under the write lock. Group membership is irrelevant to site-level recovery. */
    public function issueAdminReset(int $adminId, string $login): ?array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $target = $this->one('SELECT id, login, email, lang FROM users WHERE login = ? AND super_admin = 0
                AND EXISTS (SELECT 1 FROM users issuer WHERE issuer.id = ? AND issuer.super_admin = 1)', [$login, $adminId]);
            if ($target !== null) {
                $target['token'] = $this->storeReset((int) $target['id'], empty($target['email']) ? 3 * 86400 : 3600, $adminId, $target['email']);
            }
            $this->pdo->exec('COMMIT');
            return $target;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    private function storeReset(int $userId, int $ttl, int $issuerId, ?string $email): string
    {
        $token = bin2hex(random_bytes(32));
        $this->run('DELETE FROM password_resets WHERE user_id = ? OR expires_at < ?', [$userId, time()]);
        $this->run('INSERT INTO password_resets (token_hash, user_id, expires_at, recovery_owner_id, delivery_email) VALUES (?, ?, ?, ?, ?)', [hash('sha256', $token), $userId, time() + $ttl, $issuerId, $email]);
        return $token;
    }

    public function userByReset(string $token): ?array
    {
        return $this->one(
            'SELECT u.*, r.recovery_owner_id, r.delivery_email FROM password_resets r JOIN users u ON u.id = r.user_id
             WHERE r.token_hash = ? AND r.expires_at >= ? AND (r.recovery_owner_id = 0 OR
                (u.super_admin = 0 AND EXISTS (SELECT 1 FROM users issuer WHERE issuer.id = r.recovery_owner_id AND issuer.super_admin = 1)))',
            [hash('sha256', $token), time()]
        );
    }

    /** Check the issuer's current role and consume the link under the same write lock. */
    public function resetPassword(string $token, string $password, string $login): ?array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $user = $this->userByReset($token);
            if ($user !== null) {
                $id = (int) $user['id'];
                if ($user['pending']) {
                    $this->run('UPDATE users SET login = ? WHERE id = ?', [$login, $id]);
                }
                $this->setPassword($id, $password);
                $this->verifyEmail($id, $user['delivery_email']);
                $user = $this->userById($id);
            }
            $this->pdo->exec('COMMIT');

            return $user;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    // groups

    public function createGroup(int $ownerId, string $name, ?int $recommended, ?int $max, ?string $date, string $displayName): int
    {
        $this->pdo->beginTransaction();
        try {
            $this->run(
                'INSERT INTO groups_ (name, budget_recommended, budget_max, exchange_date, owner_id, invite_token) VALUES (?, ?, ?, ?, ?, ?)',
                [$name, $recommended, $max, $date, $ownerId, bin2hex(random_bytes(12))]
            );
            $groupId = (int) $this->pdo->lastInsertId();
            $this->run('INSERT INTO members (group_id, user_id, display_name, last_visited_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)', [$groupId, $ownerId, $displayName]);
            $this->setOrganizer($ownerId);
            $this->event($groupId, 'created', $displayName);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $groupId;
    }

    public function updateGroup(int $groupId, string $name, ?int $recommended, ?int $max, ?string $date): void
    {
        $this->run('UPDATE groups_ SET name = ?, budget_recommended = ?, budget_max = ?, exchange_date = ? WHERE id = ?', [$name, $recommended, $max, $date, $groupId]);
    }

    public function group(int $id): ?array
    {
        return $this->one('SELECT * FROM groups_ WHERE id = ?', [$id]);
    }

    /** Inbox references are token hashes and require the bound account. Shared URLs carry a bearer token. */
    public function groupByInvite(string $token, ?int $inboxUserId = null): ?array
    {
        return $this->one(
            'WITH invitation (group_id, personal, invited_user, recipient_email) AS (
                 SELECT id, 0, NULL, NULL FROM groups_ WHERE invite_token = ?
                 UNION ALL
                 SELECT i.group_id, 1, COALESCE(i.user_id, (SELECT id FROM users WHERE email = i.recipient_email)), i.recipient_email FROM group_invitations i
                 LEFT JOIN users u ON u.id = i.user_id
                 WHERE i.token_hash = ? AND i.expires_at > ?
                   AND (? IS NULL OR (i.user_id = ? AND (i.recipient_email IS NULL OR (u.email_verified = 1 AND u.email = i.recipient_email))))
             )
             SELECT g.id, g.name, g.owner_id, g.registration_open, g.drawn_at, owner.display_name AS organizer_name,
                    i.personal, i.invited_user, i.recipient_email
             FROM invitation i JOIN groups_ g ON g.id = i.group_id
             JOIN members owner ON owner.group_id = g.id AND owner.user_id = g.owner_id',
            [$inboxUserId === null ? $token : null, $inboxUserId === null ? hash('sha256', $token) : $token, time(), $inboxUserId, $inboxUserId]
        );
    }

    /** Evaluate again under the write lock when registering or accepting. */
    public static function inviteOpen(?array $group, ?int $userId): bool
    {
        return $group !== null && $group['drawn_at'] === null && ($group['registration_open'] || $group['personal'])
            && ($group['invited_user'] === null || (int) $group['invited_user'] === $userId);
    }

    public function registerWithInvite(string $token, array $form, string $password, string $lang): ?int
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $group = $this->groupByInvite($token);
            $id = self::inviteOpen($group, null) && $this->userByLogin($form['login']) === null && $this->userByEmail($form['email']) === null
                ? $this->createUser($form['login'], $form['email'] === '' ? null : $form['email'], $password, $form['name'], $lang)
                : null;
            // Bind an individual invitation to the account that registered with it.
            if ($id !== null) {
                $this->run('UPDATE group_invitations SET user_id = ? WHERE token_hash = ?', [$id, hash('sha256', $token)]);
                $this->verifyEmail($id, $group['recipient_email']);
            }
            $this->pdo->exec('COMMIT');
            return $id;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public function acceptInvite(string $token, int $userId, string $name, bool $fromInbox = false): bool
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $group = $this->groupByInvite($token, $fromInbox ? $userId : null);
            $accepted = self::inviteOpen($group, $userId) && $this->member((int) $group['id'], $userId) === null;
            if ($accepted) {
                $this->join((int) $group['id'], $userId, $name);
                $this->recordGroupVisit((int) $group['id'], $userId);
                if (!$fromInbox) {
                    $this->verifyEmail($userId, $group['recipient_email']);
                }
                $this->run('DELETE FROM group_invitations WHERE group_id = ? AND (user_id = ? OR token_hash = ?)',
                    [$group['id'], $userId, $fromInbox ? $token : hash('sha256', $token)]);
            }
            $this->pdo->exec('COMMIT');
            return $accepted;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    private function verifyEmail(int $userId, ?string $email): void
    {
        if ($email !== null) {
            $this->run('UPDATE users SET email_verified = 1 WHERE id = ? AND email = ?', [$userId, $email]);
        }
    }

    /** Repeated invitations to the same group appear once. Membership, including a block, hides them. */
    public function pendingInvitations(int $userId): array
    {
        return $this->all('SELECT g.name, owner.display_name AS organizer_name, MAX(i.token_hash) AS reference
            FROM group_invitations i JOIN groups_ g ON g.id = i.group_id JOIN users u ON u.id = i.user_id
            JOIN members owner ON owner.group_id = g.id AND owner.user_id = g.owner_id
            WHERE i.user_id = ? AND i.expires_at > ? AND g.drawn_at IS NULL
              AND (i.recipient_email IS NULL OR (u.email_verified = 1 AND u.email = i.recipient_email))
              AND NOT EXISTS (SELECT 1 FROM members m WHERE m.group_id = g.id AND m.user_id = i.user_id)
            GROUP BY g.id ORDER BY MAX(i.expires_at) DESC, g.id DESC', [$userId, time()]);
    }

    public function declineInvitation(string $reference, int $userId): bool
    {
        $st = $this->pdo->prepare('DELETE FROM group_invitations WHERE user_id = ? AND group_id IN
            (SELECT i.group_id FROM group_invitations i JOIN users u ON u.id = i.user_id
             WHERE i.token_hash = ? AND i.user_id = ? AND i.expires_at > ?
               AND (i.recipient_email IS NULL OR (u.email_verified = 1 AND u.email = i.recipient_email)))');
        $st->execute([$userId, $reference, $userId, time()]);
        return $st->rowCount() > 0;
    }

    public function personalInvite(int $groupId, string $email): string
    {
        $token = bin2hex(random_bytes(12));
        $this->run('DELETE FROM group_invitations WHERE expires_at <= ?', [time()]);
        $this->run('INSERT INTO group_invitations (token_hash, group_id, user_id, recipient_email, expires_at) VALUES (?, ?, (SELECT id FROM users WHERE email = ?), ?, ?)',
            [hash('sha256', $token), $groupId, $email, $email, time() + 7 * 86400]);

        return $token;
    }

    public function rotateInvite(int $groupId, int $ownerId, string $previous): bool
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('UPDATE groups_ SET invite_token = ? WHERE id = ? AND owner_id = ? AND invite_token = ? AND drawn_at IS NULL');
            $st->execute([bin2hex(random_bytes(12)), $groupId, $ownerId, $previous]);
            $changed = $st->rowCount() === 1;
            if ($changed) {
                $this->run('DELETE FROM group_invitations WHERE group_id = ?', [$groupId]);
            }
            $this->pdo->commit();
            return $changed;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> groups of a user with member counts */
    public function groupsOf(int $userId): array
    {
        return $this->all(
            'SELECT g.*, (SELECT COUNT(*) FROM members m2 WHERE m2.group_id = g.id) AS member_count
             FROM groups_ g JOIN members m ON m.group_id = g.id WHERE m.user_id = ? AND m.blocked = 0 ORDER BY g.created_at DESC',
            [$userId]
        );
    }

    /** Use the selected membership when accessible, or the only accessible membership. */
    public function currentGroupId(int $userId, int $selected): ?int
    {
        $row = $this->one('SELECT CASE WHEN COUNT(*) = 1 THEN MIN(group_id)
            ELSE MAX(CASE WHEN group_id = ? THEN group_id END) END AS id
            FROM members WHERE user_id = ? AND blocked = 0', [$selected, $userId]);
        return $row['id'] === null ? null : (int) $row['id'];
    }

    /** Read-only site overview. Project only the fields displayed to the site administrator. */
    public function groupSummaries(int $viewerId): array
    {
        return $this->all(
            "SELECT g.name, owner.login AS owner_login, g.created_at, COUNT(m.id) AS member_count, g.drawn_at IS NOT NULL AS drawn,
                    CASE WHEN mine.id IS NULL THEN 'none' WHEN g.owner_id = viewer.id THEN 'admin' ELSE 'member' END AS viewer_role
             FROM groups_ g JOIN users owner ON owner.id = g.owner_id
             JOIN users viewer ON viewer.id = ? AND viewer.super_admin = 1
             LEFT JOIN members mine ON mine.group_id = g.id AND mine.user_id = viewer.id AND mine.blocked = 0
             LEFT JOIN members m ON m.group_id = g.id
             GROUP BY g.id ORDER BY g.created_at DESC, g.id DESC",
            [$viewerId]
        );
    }

    // members

    public function member(int $groupId, int $userId): ?array
    {
        return $this->one('SELECT * FROM members WHERE group_id = ? AND user_id = ?', [$groupId, $userId]);
    }

    public function memberById(int $groupId, int $memberId): ?array
    {
        return $this->one('SELECT * FROM members WHERE group_id = ? AND id = ?', [$groupId, $memberId]);
    }

    /**
     * Public list of a group: names and readiness only. Never select wish or recipient here,
     * because this list is rendered for every member.
     *
     * @return list<array{id: int, user_id: int, display_name: string, ready: int, blocked: int, login_locked: int}>
     */
    public function publicMembers(int $groupId): array
    {
        return $this->all('SELECT m.id, m.user_id, m.display_name, m.ready, m.blocked, CASE WHEN u.login_locked = 1 AND g.owner_id = (' . self::UNLOCK_OWNER_SQL . ') THEN 1 ELSE 0 END AS login_locked
            FROM members m JOIN users u ON u.id = m.user_id JOIN groups_ g ON g.id = m.group_id WHERE m.group_id = ? ORDER BY m.joined_at, m.id', [$groupId]);
    }

    public function join(int $groupId, int $userId, string $displayName, string $event = 'joined'): void
    {
        $this->run('INSERT INTO members (group_id, user_id, display_name) VALUES (?, ?, ?)', [$groupId, $userId, $displayName]);
        $this->event($groupId, $event, $displayName);
    }

    /** Group pages display minutes. Repeated visits in the same UTC minute keep the stored value. */
    public function recordGroupVisit(int $groupId, int $userId): void
    {
        $this->run("UPDATE members SET last_visited_at = CURRENT_TIMESTAMP
            WHERE group_id = ? AND user_id = ? AND blocked = 0
            AND (last_visited_at IS NULL OR last_visited_at < strftime('%Y-%m-%d %H:%M:00', 'now'))", [$groupId, $userId]);
    }

    /** @return array<int, string|null> UTC visits keyed by membership id */
    public function lastVisitsForOwner(int $groupId, int $ownerId): array
    {
        $st = $this->pdo->prepare('SELECT m.id, m.last_visited_at FROM members m
            JOIN groups_ g ON g.id = m.group_id WHERE g.id = ? AND g.owner_id = ?');
        $st->execute([$groupId, $ownerId]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function renameMember(int $memberId, string $displayName): void
    {
        $this->run('UPDATE members SET display_name = ? WHERE id = ?', [$displayName, $memberId]);
    }

    /** A group owner's card contains only the local identity and actions available in this group. */
    public function memberForEdit(int $groupId, int $memberId, int $ownerId): ?array
    {
        return $this->one('SELECT m.id, m.user_id, m.display_name, m.ready, m.blocked,
                CASE WHEN g.owner_id = (' . self::UNLOCK_OWNER_SQL . ') THEN u.login_locked ELSE 0 END AS login_locked
            FROM members m JOIN users u ON u.id = m.user_id JOIN groups_ g ON g.id = m.group_id
            WHERE g.owner_id = ? AND m.group_id = ? AND m.id = ?', [$ownerId, $groupId, $memberId]);
    }

    public function setRegistrationOpen(int $groupId, bool $open): void
    {
        $this->run('UPDATE groups_ SET registration_open = ? WHERE id = ?', [$open ? 1 : 0, $groupId]);
    }

    public function saveWish(int $memberId, string $wish, bool $surprise): void
    {
        $ready = $surprise || trim($wish) !== '' ? 1 : 0;
        $this->run('UPDATE members SET wish = ?, surprise = ?, ready = ? WHERE id = ?', [$wish, $surprise ? 1 : 0, $ready, $memberId]);
    }

    /** Removes the member with the wish for good; an account left with no group (and not an organiser) goes too. */
    public function removeMember(int $groupId, int $memberId): void
    {
        $member = $this->memberById($groupId, $memberId);
        if ($member === null) {
            return;
        }
        $this->pdo->beginTransaction();
        $this->run('DELETE FROM members WHERE group_id = ? AND id = ?', [$groupId, $memberId]);
        $this->deleteOrphanUser((int) $member['user_id']);
        $this->pdo->commit();
    }

    /**
     * Deletes a group with its members, wishes, pairs and events; accounts left with no group (and not
     * organisers) go too. The group's admin always keeps the account.
     */
    public function deleteGroup(int $groupId): void
    {
        $group = $this->group($groupId);
        $ownerId = $group !== null ? (int) $group['owner_id'] : 0;
        $users = array_filter(
            array_map('intval', array_column($this->all('SELECT user_id FROM members WHERE group_id = ?', [$groupId]), 'user_id')),
            fn (int $uid) => $uid !== $ownerId
        );
        $this->pdo->beginTransaction();
        $this->run('UPDATE members SET recipient_member_id = NULL WHERE group_id = ?', [$groupId]);
        $this->run('DELETE FROM events WHERE group_id = ?', [$groupId]);
        $this->run('DELETE FROM questions WHERE group_id = ?', [$groupId]);
        $this->run('DELETE FROM contact_messages WHERE group_id = ?', [$groupId]);
        $this->run('DELETE FROM members WHERE group_id = ?', [$groupId]);
        $this->run('DELETE FROM groups_ WHERE id = ?', [$groupId]);
        foreach ($users as $uid) {
            $this->deleteOrphanUser((int) $uid);
        }
        $this->pdo->commit();
    }

    private function deleteOrphanUser(int $userId): void
    {
        $this->run(
            'DELETE FROM users WHERE id = ? AND organizer = 0 AND super_admin = 0
             AND NOT EXISTS (SELECT 1 FROM members WHERE user_id = users.id)
             AND NOT EXISTS (SELECT 1 FROM groups_ WHERE owner_id = users.id)
             AND NOT EXISTS (SELECT 1 FROM group_invitations WHERE user_id = users.id AND expires_at > ?)',
            [$userId, time()]
        );
    }

    public function setBlocked(int $memberId, bool $blocked): void
    {
        $this->run('UPDATE members SET blocked = ? WHERE id = ?', [$blocked ? 1 : 0, $memberId]);
    }

    /** The member this giver gives to, with the wish. Only for the giver's own page or the owner's reveal. */
    public function recipientOf(array $giver): ?array
    {
        if ($giver['recipient_member_id'] === null) {
            return null;
        }

        return $this->one('SELECT id, display_name, wish, surprise FROM members WHERE id = ? AND group_id = ? AND blocked = 0', [$giver['recipient_member_id'], $giver['group_id']]);
    }

    /** Who gives to this member (to tell the giver that the wish changed). */
    public function giverOf(int $memberId): ?array
    {
        return $this->one(
            'SELECT m.*, u.email, u.lang FROM members m JOIN users u ON u.id = m.user_id JOIN members recipient ON recipient.id = m.recipient_member_id AND recipient.group_id = m.group_id
             WHERE recipient.id = ? AND m.blocked = 0',
            [$memberId]
        );
    }

    /** @return list<array<string, mixed>> members with their user email and language, for mail */
    public function membersWithEmail(int $groupId): array
    {
        return $this->all(
            'SELECT m.id, m.display_name, m.ready, m.blocked, u.email, u.lang, u.id AS user_id FROM members m JOIN users u ON u.id = m.user_id WHERE m.group_id = ?',
            [$groupId]
        );
    }

    /** @param array<int, int> $pairs giver member id => recipient member id */
    public function saveDraw(int $groupId, array $pairs): bool
    {
        $this->pdo->beginTransaction();
        try {
            // claim the draw first: a second, simultaneous draw (phone and laptop) finds it taken and stops
            $claim = $this->pdo->prepare('UPDATE groups_ SET drawn_at = CURRENT_TIMESTAMP WHERE id = ? AND drawn_at IS NULL');
            $claim->execute([$groupId]);
            if ($claim->rowCount() !== 1) {
                $this->pdo->rollBack();

                return false;
            }
            // Someone may have accepted an invitation since the owner loaded the roster.
            $current = array_column($this->all('SELECT id FROM members WHERE group_id = ? AND blocked = 0 ORDER BY id', [$groupId]), 'id');
            $expected = array_keys($pairs);
            sort($expected, SORT_NUMERIC);
            $recipients = array_values($pairs);
            sort($recipients, SORT_NUMERIC);
            if ($current !== $expected || $current !== $recipients) {
                $this->pdo->rollBack();
                return false;
            }
            $st = $this->pdo->prepare('UPDATE members SET recipient_member_id = ? WHERE id = ? AND group_id = ?');
            foreach ($pairs as $giver => $recipient) {
                $st->execute([$recipient, $giver, $groupId]);
            }
            $this->pdo->commit();

            return true;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function resetDraw(int $groupId): void
    {
        $this->pdo->beginTransaction();
        $this->run('DELETE FROM questions WHERE group_id = ?', [$groupId]); // they belong to the old pairs
        $this->run('UPDATE members SET gift_bought = 0 WHERE group_id = ?', [$groupId]);
        $this->run('UPDATE groups_ SET reminder_sent_at = NULL WHERE id = ?', [$groupId]);
        $this->run('UPDATE members SET recipient_member_id = NULL WHERE group_id = ?', [$groupId]);
        $this->run('UPDATE groups_ SET drawn_at = NULL WHERE id = ?', [$groupId]);
        $this->pdo->commit();
    }

    // gifts and anonymous questions (after the draw)

    public function setGiftBought(int $memberId, bool $bought): void
    {
        $this->run('UPDATE members SET gift_bought = ? WHERE id = ?', [$bought ? 1 : 0, $memberId]);
    }

    /** @return array{bought: int, total: int} across active members (no pairs revealed) */
    public function giftProgress(int $groupId): array
    {
        $row = $this->one('SELECT COALESCE(SUM(gift_bought), 0) AS bought, COUNT(*) AS total FROM members WHERE group_id = ? AND blocked = 0 AND recipient_member_id IS NOT NULL', [$groupId]);

        return ['bought' => (int) $row['bought'], 'total' => (int) $row['total']];
    }

    public function askQuestion(int $groupId, int $giverMemberId, int $recipientMemberId, string $question): bool
    {
        $insert = $this->pdo->prepare('INSERT INTO questions (group_id, giver_member_id, recipient_member_id, question)
            SELECT g.id, giver.id, recipient.id, ? FROM groups_ g
            JOIN members giver ON giver.group_id = g.id
            JOIN members recipient ON recipient.group_id = g.id AND recipient.id = giver.recipient_member_id
            WHERE g.id = ? AND g.drawn_at IS NOT NULL AND giver.id = ? AND recipient.id = ? AND giver.blocked = 0 AND recipient.blocked = 0');
        $insert->execute([$question, $groupId, $giverMemberId, $recipientMemberId]);
        return $insert->rowCount() === 1;
    }

    /** Only questions between the two current members of the same draw are visible or answerable. */
    private const QUESTION_PAIR = ' FROM questions q
        JOIN members giver ON giver.id = q.giver_member_id AND giver.group_id = q.group_id
        JOIN members recipient ON recipient.id = q.recipient_member_id AND recipient.group_id = q.group_id
        WHERE giver.recipient_member_id = recipient.id AND giver.blocked = 0 AND recipient.blocked = 0';

    public function questionsAskedBy(int $giverMemberId): array
    {
        return $this->all('SELECT q.id, q.question, q.answer, q.created_at' . self::QUESTION_PAIR . ' AND giver.id = ? ORDER BY q.id', [$giverMemberId]);
    }

    /** The recipient never sees who asked. */
    public function questionsFor(int $recipientMemberId): array
    {
        return $this->all('SELECT q.id, q.question, q.answer, q.created_at' . self::QUESTION_PAIR . ' AND recipient.id = ? ORDER BY q.id', [$recipientMemberId]);
    }

    public function answerQuestion(int $questionId, int $recipientMemberId, string $answer): ?int
    {
        $st = $this->pdo->prepare('UPDATE questions SET answer = ?, answered_at = CURRENT_TIMESTAMP
            WHERE id IN (SELECT q.id' . self::QUESTION_PAIR . ' AND q.id = ? AND recipient.id = ? AND q.answer IS NULL)');
        $st->execute([$answer, $questionId, $recipientMemberId]);
        if ($st->rowCount() !== 1) {
            return null;
        }
        $row = $this->one('SELECT giver.id' . self::QUESTION_PAIR . ' AND q.id = ? AND recipient.id = ?', [$questionId, $recipientMemberId]);
        return $row === null ? null : (int) $row['id'];
    }

    public function memberWithUser(int $groupId, int $memberId): ?array
    {
        return $this->one('SELECT m.*, u.email, u.lang FROM members m JOIN users u ON u.id = m.user_id WHERE m.group_id = ? AND m.id = ? AND m.blocked = 0', [$groupId, $memberId]);
    }

    // messages to the group admin

    public const CONTACT_TOPICS = ['rules', 'wish', 'my_santa', 'my_recipient', 'draw', 'invite', 'account', 'app', 'other'];

    public function sendContact(int $groupId, int $userId, string $topic, string $message): bool
    {
        $insert = $this->pdo->prepare('INSERT INTO contact_messages (group_id, user_id, member_id, author_name, topic, message)
            SELECT group_id, user_id, id, display_name, ?, ? FROM members WHERE group_id = ? AND user_id = ? AND blocked = 0');
        $insert->execute([$topic, $message, $groupId, $userId]);
        return $insert->rowCount() === 1;
    }

    public function contactsBy(int $userId, int $groupId): array
    {
        return $this->all('SELECT c.*, g.name AS group_name FROM contact_messages c
            JOIN groups_ g ON g.id = c.group_id
            JOIN members m ON m.id = c.member_id AND m.group_id = c.group_id AND m.user_id = c.user_id
            WHERE m.user_id = ? AND g.id = ? AND m.blocked = 0 ORDER BY c.id DESC', [$userId, $groupId]);
    }

    public function contactsForOwner(int $ownerId, int $groupId): array
    {
        return $this->all('SELECT c.*, g.name AS group_name, c.author_name AS from_name,
                (m.id IS NOT NULL AND m.blocked = 0) AS can_reply
            FROM contact_messages c JOIN groups_ g ON g.id = c.group_id
            LEFT JOIN members m ON m.id = c.member_id AND m.group_id = c.group_id AND m.user_id = c.user_id
            WHERE g.owner_id = ? AND c.group_id = ? ORDER BY (c.answer IS NULL AND m.blocked = 0) DESC, c.id DESC', [$ownerId, $groupId]);
    }

    private const ACTIVE_CONTACT = ' FROM contact_messages c JOIN groups_ g ON g.id = c.group_id
        JOIN members m ON m.group_id = c.group_id AND m.id = c.member_id AND m.user_id = c.user_id
        WHERE g.owner_id = ? AND g.id = ? AND c.answer IS NULL AND m.blocked = 0';

    public function unansweredForOwner(int $ownerId, int $groupId): int
    {
        return (int) $this->one('SELECT COUNT(*) AS n' . self::ACTIVE_CONTACT, [$ownerId, $groupId])['n'];
    }

    public function answerContact(int $messageId, int $ownerId, int $groupId, string $answer): ?array
    {
        $st = $this->pdo->prepare('UPDATE contact_messages SET answer = ?, answered_at = CURRENT_TIMESTAMP
            WHERE id IN (SELECT c.id' . self::ACTIVE_CONTACT . ' AND c.id = ?)');
        $st->execute([$answer, $ownerId, $groupId, $messageId]);
        if ($st->rowCount() !== 1) {
            return null;
        }
        return $this->one('SELECT u.id, u.email, u.lang FROM contact_messages c
            JOIN members m ON m.id = c.member_id AND m.group_id = c.group_id AND m.user_id = c.user_id
            JOIN users u ON u.id = m.user_id WHERE c.id = ? AND c.group_id = ? AND m.blocked = 0', [$messageId, $groupId]);
    }

    // events (shown to the group owner only; never wishes or pairs)

    public function event(int $groupId, string $type, string $name = ''): void
    {
        $this->run('INSERT INTO events (group_id, type, name) VALUES (?, ?, ?)', [$groupId, $type, $name]);
    }

    /** @return list<array<string, mixed>> */
    public function events(int $groupId, int $limit = 30): array
    {
        return $this->all('SELECT type, name, created_at FROM events WHERE group_id = ? ORDER BY id DESC LIMIT ' . $limit, [$groupId]);
    }
}
