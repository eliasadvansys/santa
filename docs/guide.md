# Secret Santa guide

[README](../README.md) · [Contributing](../CONTRIBUTING.md)

## Server requirements

Use Apache with mod_rewrite, AllowOverride All and HTTPS. Plain HTTP is
denied unless the local Compose environment enables SANTA_LOCAL. Keep the
web root limited to app/. Exclude tests, development dependencies and sample
configuration from deployment. Never publish data or local settings.

No account receives site administrator access by name. Existing administrator
roles persist. If administration is needed on a new installation, verify the
intended account ID and ownership directly with the operator before setting
`users.super_admin` to 1 for that single active account in SQLite.

## Configuration

Set `SANTA_DATA_DIR` to an absolute, writable directory outside the web root.
The HTTP process and the reminder job must share it. The application reads
`config.local.php` from that directory. Values in the file override the
environment. See the [example](../app/config.local.php.example).

| Variable | Purpose |
| --- | --- |
| `SANTA_BASE_URL` | Public HTTPS origin for invitations and email links |
| `SANTA_ORGANIZER_TOKEN` | Secret registration path, 24–128 alphanumeric characters. Leave empty to disable it. |
| `SANTA_MAIL_FROM` | Sender address |
| `SANTA_SMTP_HOST`, `SANTA_SMTP_PORT` | SMTP relay and port |
| `SANTA_SMTP_USER`, `SANTA_SMTP_PASSWORD` | Relay credentials for authenticated delivery |

Set the reply address with the `contact` key in the local file. Replace all
example addresses before enabling mail. Keep `SANTA_LOCAL` unset on servers.
Use PHP 8.5 with PDO SQLite, Composer 2 and Apache modules rewrite, headers
and expires. Install runtime dependencies with `composer install --no-dev
--working-dir=app`. Point the virtual host at `app/` and verify that
`/src/`, `/vendor/` and `/composer.json` return 403.

## How groups work

0. Registration is by invitation. Without a link it only offers login. Sign-up is open
   only through a group invite link or the secret organiser link
   (`/<organizer_token>` from the config). Every signed-in member can create
   private groups immediately, including accounts created before 0.3.0.
   The creator administers that group and retains their other memberships.
   The Current group link appears when a member has selected an accessible group
   or belongs to exactly one accessible group.
1. Accounts: a unique permanent alphanumeric **login** (3–30 characters), a display name, the password twice and an **optional email** for
   notifications (a welcome letter on sign-up, no confirmation needed; without
   an email a member follows everything on the site). Everyone edits their name,
   email and password on `/profile` (email and password need the current
   password); the profile name is the default when joining or creating a group. Members can change their own name on each group page independently.
   An organiser signs up and creates a group: name,
   suggested and maximum budget in euro, gift exchange date.
2. The group page offers a shared invitation in any supported language. On
   opening it, a visitor sees the group and its organiser. Once signed in,
   they choose their display name for that group and confirm before appearing on the
   roster. Only then does the organiser receive a join notification.
3. Each member writes a wish or ticks "make it a surprise". Everyone sees the
   member list, who has filled in, and the group status (waiting / ready / drawn).
4. When everyone has filled in and there are at least 3 members, the creator
   runs the draw after a confirmation page (members with email receive a notification). Every
   member then sees only who they give to and that person's wish.
5. The creator can send a personal invitation by email.
   It is valid once for seven days, including when the shared link is paused.
   Existing members sign in with their login or email and password. If they
   enter their existing email during sign-up, the login form keeps the invitation.
   Opening the link while signed in goes directly to the group name and confirmation.
   My groups lists personal invitations for verified addresses and lets recipients
   open or decline them. Following an emailed invitation and accepting it with
   the matching account, registering with that address from its emailed link, or
   using email recovery verifies the mailbox. Changing the address clears its verification.
   If delivery fails, the creator can retry or share the group link. Generating a new group link revokes the
   old link and all outstanding personal invitations for that group.
   Other controls include editing a member's group name, pausing or reopening
   the shared link, and a member card with three hidden items (the wish, who they give to, who gives to
   them), each shown on its own after a small inline confirmation, never on the
   admin's own card, reminders to members who have not filled in (after a
   confirmation), blocking a member (no access, left out of the draw;
   reversible; after the draw only through a confirmation that says the pairs
   need a restart), deleting a member for good before the draw and deleting the
   whole group (both with a confirmation page; an account left with no group and
   not an organiser is deleted too, so the same email can sign up again),
   restarting the draw (with a warning), a dispute view that shows one member's
   recipient after a warning, and a feed of recent events (joins, wishes filled
   in, draws; never wishes or pairs).
6. After the draw a giver can tick "gift bought" (everyone sees "gifts bought:
   N of M", no pairs) and ask their recipient anonymous questions; the
   recipient answers on the site and never learns who asked. Links in wishes
   and answers are clickable. A member with a single group lands on it
   directly. The first menu link, My groups, opens `/groups` with memberships first (each card shows your role in that group), the site administrator's overview next,
   and group creation at the bottom. The second link, Current group, returns to the selected draw. Five wrong passwords lock the account.
   An owner can clear a login lock only for an ordinary account with a single
   unblocked membership in their group. Other accounts unlock after 15 minutes.
   Users can recover through their own email. Only the site administrator can
   initiate assisted recovery, by exact login under My groups. An account with
   an email gets the one-hour link directly. For accounts without email, the
   site administrator can hand the member a one-time link valid for three days.
   Changing the account email revokes outstanding links. Setting a new password
   ends other sessions and consumes outstanding links.
7. "Contact the admin" (`/contact`, a speech-bubble icon at the top next to
   the profile icon and the language globe) opens the current group’s conversation.
   The conversation, member names and unanswered count belong to that group.
   A direct visit to `/contact` offers a group choice when needed. The member
   selects a topic and writes to the group owner. Both receive email notifications
   with a link back to the same conversation. Messages retain their group-local
   author name. Removing a member archives the conversation for that group
   owner. A new membership starts a separate conversation.
8. Letters (only to members with an email): welcome; password reset; to the creator "new member" and "everyone is
   ready"; to all "the draw is done"; to a giver "your recipient changed the
   wish"; reminders. Letters link to the site and never name a recipient.
9. Russian, English, Latvian and Lithuanian (a globe with the language code at
   the top opens the native picker; the browser's language is picked first);
   letters use each user's language.
10. Versions and "about": the menu has "about" with two pages, `/about` (what
   the service is, "implemented by EA Code" linking to eacode.lv) and `/history` (every
   version with its date and changes). A release marked `notify` shows a popup
   once to every logged-in member who joined before it; closing it is stored
   in `users.seen_release`, so it does not come back on any device. Accounts
   created later start at the current version and never see older notices.
11. The site administrator’s My groups page lists every group's name, their own role or lack of participation, its administrator's login,
    its creation date and time in Europe/Riga, the number of members (including blocked members) and whether the draw has taken place.
    The list contains no invitation links. Opening a group requires membership
    and managing it requires ownership, including for the site administrator.

### Releasing a version with a notice

To announce a release, add an entry at the top of
`Releases::ALL` in `app/src/Releases.php` (`version`, `date` = deploy day,
`notify` => true), write its notes as `release.<version>` in all four
`app/lang/*.php` files (one change per line, plain words for family members), and
check the notice locally before deployment. PHPUnit fails if a language lacks the notes. Changes nobody needs to
hear about get an entry with `notify` => false, or none.

## Code

```text
app/                        # web root
  index.php                 # front controller, error page
  .htaccess                 # rewrites to index.php; denies src, templates, lang, vendor, var, tests
  src/App.php               # sessions, CSRF, routes and handlers
  src/Repo.php              # all SQL
  src/Db.php                # PDO SQLite connection and schema (created on first use)
  src/Draw.php              # the draw: shuffle, one circle
  src/Mailer.php            # SMTP via symfony/mailer, plain-text letters
  src/I18n.php, lang/       # ru, en, lv, lt — same keys and placeholders (PHPUnit checks)
  src/Config.php            # data folder, base URL, SMTP settings
  src/Releases.php          # version list (newest first) and which notices a user has not closed
  templates/                # Twig: layout (one card), pages
  assets/                   # self-hosted fonts, licences and favicon
  bin/remind.php            # daily cron: letter 3 days before the exchange date (CLI only, denied on the web)
  tests/                    # PHPUnit (local only, not deployed)
  config.local.php.example  # template for the server's config (not deployed)
```

Routes: `/invitations/{reference}`, `/invitations/{reference}/decline`, `/admin/password-reset`, `/`, `/groups`, `/g/{id}/name`, `/register`, `/login`, `/logout`, `/forgot`, `/reset`, `/profile`,
`/contact` (+ `/contact/send`, `/contact/answer`), `/about`, `/history`,
`/release/seen` (POST),
`/language/{ru|en|lv|lt}`, `/new`, `/join/{token}`, `/g/{id}` and its POST actions
`wish`, `draw`, `redraw`, `remove`, `reveal`, `remind`, `registration`, `invite/rotate`, and the
owner's pages `/g/{id}/add` and `/g/{id}/member/{mid}`. Every POST carries a
CSRF token; owner actions check the owner on the server.

## Data

Back up SQLite before the first request or reminder job with a new version.
Both entry points can migrate the schema. Use a consistent SQLite backup and
test restoring it on an isolated instance. Protect the backup like the live
database. After a multi-group installation accepts writes, roll back only to
a build that keeps messages scoped to each group and restricts assisted
recovery to the site administrator. Version 0.2.1 lacks those safeguards.

The data folder is outside the web root: `SANTA_DATA_DIR`, by default
`../../data/santa` from the app.

| Table | Holds |
| --- | --- |
| `users` | login (unique, case-insensitive), email (optional, unique), mailbox verification, password hash, name, language, `pending` (added by an owner, no own password yet), `created_by` (that owner), `organizer` (standalone account after organiser sign-up or group creation), `super_admin` (site overview), `seen_release` (newest release notice closed) |
| `groups_` | name, budget (suggested, maximum), date, owner, invite token, `registration_open`, draw time |
| `group_invitations` | single-use invitation token hash, group, recipient email, optional recipient account and expiry |
| `members` | group, user, display name, wish, surprise, ready, `blocked`, recipient, nullable UTC `last_visited_at` |
| `password_resets` | Token hash, user, expiry and `recovery_owner_id` (issuing site administrator or 0 for personal recovery). |
| `questions` | anonymous questions: group, giver, recipient, question, answer (the recipient's views never select the giver) |
| `contact_messages` | messages to the group admin: group, membership, local name at send time, author account, topic, text, answer |
| `events` | owner's feed: type, member name, time |

Settings come from environment variables (local Docker) or
`data/santa/config.local.php` (server), see `app/config.local.php.example`.

Use a dedicated SMTP relay outside local development. Keep credentials outside
the repository. Schedule `php app/bin/remind.php` daily for reminders.

## Limitations

- The `users` table changed shape (login, optional email) before the first
  production deploy; a `santa.sqlite` created before 2026-11-29 does not
  migrate. Use a fresh database for local tests.

- Fraunces has no Cyrillic: Russian headings use Lora (OFL, self-hosted) under
  the same font name; IBM Plex Mono covers Cyrillic itself.
- No exclusion pairs or self-service account deletion. Account lockout after
  five failed attempts does not provide general request throttling. Plan for
  rate limits on login and password recovery at the hosting layer.
- Emails are not verified at sign-up: someone could register a relative's
  address first. An unverified address does not grant access to incoming email invitations in My groups.
