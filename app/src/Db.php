<?php

declare(strict_types=1);

namespace Santa;

use PDO;

/** SQLite connection and schema. Schema upgrades preserve existing identifiers and group data. */
final class Db
{
    private const array GROUP_TABLES = [
        'groups_' => <<<'SQL'
            (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                budget_recommended INTEGER,
                budget_max INTEGER,
                exchange_date TEXT,
                owner_id INTEGER NOT NULL REFERENCES users(id),
                invite_token TEXT NOT NULL UNIQUE,
                drawn_at TEXT,
                registration_open INTEGER NOT NULL DEFAULT 1,
                reminder_sent_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL,
        'members' => <<<'SQL'
            (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL REFERENCES groups_(id) ON DELETE CASCADE,
                user_id INTEGER NOT NULL REFERENCES users(id),
                display_name TEXT NOT NULL,
                wish TEXT NOT NULL DEFAULT '',
                surprise INTEGER NOT NULL DEFAULT 0,
                gift_bought INTEGER NOT NULL DEFAULT 0,
                blocked INTEGER NOT NULL DEFAULT 0,
                ready INTEGER NOT NULL DEFAULT 0,
                recipient_member_id INTEGER REFERENCES members(id),
                joined_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_visited_at TEXT,
                UNIQUE (group_id, user_id)
            )
            SQL,
        'questions' => <<<'SQL'
            (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL REFERENCES groups_(id) ON DELETE CASCADE,
                giver_member_id INTEGER NOT NULL REFERENCES members(id) ON DELETE CASCADE,
                recipient_member_id INTEGER NOT NULL REFERENCES members(id) ON DELETE CASCADE,
                question TEXT NOT NULL,
                answer TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                answered_at TEXT
            )
            SQL,
        'contact_messages' => <<<'SQL'
            (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL REFERENCES groups_(id) ON DELETE CASCADE,
                user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
                member_id INTEGER REFERENCES members(id) ON DELETE SET NULL,
                author_name TEXT,
                topic TEXT NOT NULL,
                message TEXT NOT NULL,
                answer TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                answered_at TEXT
            )
            SQL,
    ];

    public static function connect(string $file): PDO
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the data folder.');
        }
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        self::migrate($pdo);

        return $pdo;
    }

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT, -- ids are never reused after an account is deleted
                login TEXT NOT NULL UNIQUE COLLATE NOCASE,
                email TEXT UNIQUE COLLATE NOCASE,
                password_hash TEXT NOT NULL,
                name TEXT NOT NULL,
                lang TEXT NOT NULL DEFAULT 'ru',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE IF NOT EXISTS group_invitations (
                token_hash TEXT PRIMARY KEY,
                group_id INTEGER NOT NULL REFERENCES groups_(id) ON DELETE CASCADE,
                user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
                expires_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS password_resets (
                token_hash TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                expires_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS events (
                id INTEGER PRIMARY KEY,
                group_id INTEGER NOT NULL REFERENCES groups_(id) ON DELETE CASCADE,
                type TEXT NOT NULL,
                name TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            SQL);
        foreach (self::GROUP_TABLES as $table => $definition) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS $table $definition");
        }
        // Additive columns (keep: production holds real data)
        self::addColumn($pdo, 'password_resets', 'delivery_email', 'TEXT COLLATE NOCASE');
        self::addColumn($pdo, 'users', 'email_verified', 'INTEGER NOT NULL DEFAULT 0');
        self::addColumn($pdo, 'group_invitations', 'recipient_email', 'TEXT COLLATE NOCASE');
        self::addColumn($pdo, 'groups_', 'registration_open', 'INTEGER NOT NULL DEFAULT 1');
        self::addColumn($pdo, 'users', 'pending', 'INTEGER NOT NULL DEFAULT 0'); // added by an owner, no own password yet
        self::addColumn($pdo, 'users', 'created_by', 'INTEGER'); // the owner who added this pending account
        self::addColumn($pdo, 'members', 'gift_bought', 'INTEGER NOT NULL DEFAULT 0');
        self::addColumn($pdo, 'groups_', 'reminder_sent_at', 'TEXT'); // the 3-days-before letter went out
        self::addColumn($pdo, 'members', 'blocked', 'INTEGER NOT NULL DEFAULT 0'); // blocked by the admin: no access, not in the draw
        self::addColumn($pdo, 'users', 'failed_logins', 'INTEGER NOT NULL DEFAULT 0');
        self::addColumn($pdo, 'users', 'login_locked', 'INTEGER NOT NULL DEFAULT 0');
        self::addColumn($pdo, 'users', 'locked_at', 'INTEGER'); // unix time of the lock (organisers unlock after 15 minutes) // 5 wrong passwords: only an admin (or an email reset) unlocks
        self::addColumn($pdo, 'users', 'organizer', 'INTEGER NOT NULL DEFAULT 0'); // standalone organiser account
        self::addColumn($pdo, 'users', 'seen_release', 'TEXT'); // newest release notice this user closed; NULL = joined before 0.2.0
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 1) {
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 1) {
                    $pdo->exec('ALTER TABLE users ADD COLUMN super_admin INTEGER NOT NULL DEFAULT 0');
                    $pdo->exec('ALTER TABLE password_resets ADD COLUMN recovery_owner_id INTEGER');
                    // Only legacy email invitations could have over three days of validity left.
                    $pdo->exec("UPDATE password_resets SET recovery_owner_id = 0 WHERE expires_at > strftime('%s', 'now') + 3 * 86400");
                    $pdo->exec('DELETE FROM password_resets WHERE recovery_owner_id IS NULL');
                    $pdo->exec('PRAGMA user_version = 1');
                }
                $pdo->exec('COMMIT');
            } catch (\Throwable $e) {
                $pdo->exec('ROLLBACK');
                throw $e;
            }
        }
        if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 2) {
            self::upgradeGroupTables($pdo);
        }
        self::addColumn($pdo, 'members', 'last_visited_at', 'TEXT');
        $pdo->exec(<<<'SQL'
            CREATE TRIGGER IF NOT EXISTS clear_invites_on_email_change AFTER UPDATE OF email ON users
            WHEN OLD.email IS NOT NEW.email BEGIN
                UPDATE users SET email_verified = 0 WHERE id = NEW.id;
                DELETE FROM group_invitations WHERE user_id = NEW.id AND recipient_email IS NOT NULL;
            END;
            CREATE TRIGGER IF NOT EXISTS bind_invites_on_email_verification AFTER UPDATE OF email_verified ON users
            WHEN NEW.email_verified = 1 AND NEW.email IS NOT NULL BEGIN
                UPDATE group_invitations SET user_id = NEW.id WHERE recipient_email = NEW.email AND user_id IS NULL;
            END;
            CREATE INDEX IF NOT EXISTS invitations_by_recipient ON group_invitations(user_id, group_id);
            CREATE TRIGGER IF NOT EXISTS revoke_reset_on_email_change AFTER UPDATE OF email ON users
            WHEN OLD.email IS NOT NEW.email BEGIN
                DELETE FROM password_resets WHERE user_id = NEW.id;
            END;
            SQL);
    }

    /** Preserve live IDs and relationships while adding non-reusable IDs and membership-bound correspondence. */
    private static function upgradeGroupTables(PDO $pdo): void
    {
        $foreignKeys = (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $started = false;
        try {
            $pdo->exec('BEGIN IMMEDIATE');
            $started = true;
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 2) {
                foreach (self::GROUP_TABLES as $table => $definition) {
                    $old = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = '$table'")->fetchColumn();
                    if (str_contains($old, 'AUTOINCREMENT')) {
                        continue; // Fresh installation already uses the new definition.
                    }
                    $objects = $pdo->query("SELECT sql FROM sqlite_master WHERE tbl_name = '$table' AND type IN ('index', 'trigger') AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
                    $columns = implode(', ', array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name'));
                    $pdo->exec("CREATE TABLE upgraded_$table $definition");
                    $pdo->exec("INSERT INTO upgraded_$table ($columns) SELECT $columns FROM $table");
                    $pdo->exec("DROP TABLE $table");
                    $pdo->exec("ALTER TABLE upgraded_$table RENAME TO $table");
                    foreach ($objects as $sql) {
                        $pdo->exec($sql);
                    }
                    // Old SQLite tables have no record of IDs already deleted. Reserve their low-number namespace.
                    $pdo->exec("INSERT INTO sqlite_sequence (name, seq) SELECT '$table', 0 WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = '$table')");
                    $pdo->exec("UPDATE sqlite_sequence SET seq = MAX(seq, 4294967296) WHERE name = '$table'");
                }
                $pdo->exec(<<<'SQL'
                    UPDATE contact_messages AS c
                    SET (member_id, author_name) = (
                        SELECT m.id, m.display_name FROM members m
                        WHERE m.group_id = c.group_id AND m.user_id = c.user_id AND m.joined_at < c.created_at
                    );
                    DELETE FROM password_resets WHERE recovery_owner_id > 0;
                    SQL);
                if ($pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
                    throw new \RuntimeException('Group migration failed its foreign key check.');
                }
                $pdo->exec('PRAGMA user_version = 2');
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            if ($started) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        } finally {
            $pdo->exec("PRAGMA foreign_keys = $foreignKeys");
        }
    }

    private static function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        $columns = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        return in_array($column, $columns, true);
    }

    private static function addColumn(PDO $pdo, string $table, string $column, string $definition): void
    {
        if (self::hasColumn($pdo, $table, $column)) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            // Another request may have finished the migration while this one waited for the lock.
            if (!self::hasColumn($pdo, $table, $column)) {
                $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}
