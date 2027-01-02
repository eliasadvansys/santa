# Secret Santa

Read [README.md](README.md) for setup and testing. Run checks with PHP 8.5
in Docker. Keep commits and documentation in English.

Edit only the root `AGENTS.md` for shared instructions. `CLAUDE.md` and
`.github/copilot-instructions.md` link here. The `.codex`, `.claude` and
`.copilot` directories point to `.agents`. Keep tool-specific settings out
of this shared directory. Reusable skills and plugins belong in Agent Marketplace.

The source is public. The hosted service remains invitation-only. Never deploy from
this checkout without a separate review and explicit owner approval.

Keep config.local.php, environment files, data, logs and credentials out of
Git. Use additive SQLite migrations and test upgrades with synthetic data.
Check the full invite and draw flow on a phone and desktop.

## Invariants (never break; tests cover the first three)

- **Nobody learns a pair they are not entitled to.** A member's page carries
  only their own recipient. `Repo::publicMembers()` selects names,
  readiness and the blocked flag only; never add `wish` or `recipient_member_id` to it. The admin
  sees one member's wish and pairs at a time, by POST with CSRF, only after the
  confirmation (never for the admin's own card); the data is not in the page
  before that.
- **The draw is one circle**: everyone gives once, receives once, never
  themselves (`Draw::assign`, `random_int`). Draw and reset run in a
  transaction; the draw claims `drawn_at IS NULL` first, so two draws cannot
  overwrite each other.
- **Letters never name a recipient** and never quote a wish; they carry a link.
- **Anonymous questions stay anonymous**: `Repo::questionsFor()` never selects
  the giver; letters about questions name nobody.
- **Group identity and messages**: profile changes preserve existing membership names.
  Use the selected membership's display name for group events and mail. Scope
  contact lists, unread counts, replies and notification links to one group.
- **Event feed** (owner only) records who did what, never wishes or pairs.
- **Password recovery**: personal links go to the account mailbox. Only the
  site administrator can issue assisted resets. Verify the role again on use.
  Group owners cannot read global logins, change recovery emails or issue
  reset links. Preserve a group's contact archive when someone leaves.
- **Private site**: sign-up only with a group invite or the organiser link
  (`organizer_token`, a secret in config). Every authenticated member may create a
  group. Opening an invitation or registering an account does not enrol a member.
  Show the group and organiser before the visitor confirms their group-local name.
  Offer organisers email invitations and a shared link. Preserve the invitation
  through login. Show email invitations in My groups only after mailbox verification.
  Replacing the shared link invalidates outstanding invitations for that group.
  Use membership and group ownership for private data and actions.
  The group overview for `users.super_admin` exposes the group name, owner login, creation time, member count and draw status.
- **All languages (ru, en, lv, lt) have the same keys and placeholders**
  (`app/lang/*.php`, checked by PHPUnit). UI copy goes through `t()`; the
  non-English translation files are the only non-English text in the repository.
