# Repository structure

[Documentation](README.md) · [Project overview](../README.md)

Paths are relative to the repository root. Apache serves only [app/](../app/).
Keep the database, sessions, logs and local configuration outside that directory.

```text
santa/
├── app/
│   ├── assets/
│   │   └── fonts/
│   ├── bin/
│   ├── lang/
│   ├── src/
│   ├── templates/
│   └── tests/
├── docs/
├── .github/
│   ├── ISSUE_TEMPLATE/
│   └── workflows/
├── .agents/
├── .claude  → .agents/
├── .codex   → .agents/
└── .copilot → .agents/
```

## Repository root

| Path | Purpose |
| --- | --- |
| [README.md](../README.md) | Features, local setup and test commands |
| [compose.yaml](../compose.yaml) | Local Apache and PHP service, Mailpit and the persistent data volume |
| [.gitignore](../.gitignore) | Excludes local settings, generated dependencies, SQLite files and logs |
| [LICENSE](../LICENSE) | MIT terms for the application |
| [CONTRIBUTING.md](../CONTRIBUTING.md) | Development workflow, checks and review expectations |
| [SECURITY.md](../SECURITY.md) | Private reporting channel and supported versions |
| [docs/README.md](README.md) | Documentation index |
| [docs/structure.md](structure.md) | This file and directory map |
| [docs/guide.md](guide.md) | Hosting, group permissions, data model and upgrades |

## Application entry points

| Path | Purpose |
| --- | --- |
| [app/.htaccess](../app/.htaccess) | Routes requests to PHP, restricts direct file access and sets response headers |
| [app/index.php](../app/index.php) | Loads Composer, configuration and SQLite, then starts the web application |
| [app/bin/remind.php](../app/bin/remind.php) | Scheduled CLI job for gift reminders |
| [app/composer.json](../app/composer.json) | PHP requirements, dependencies and autoloading |
| [app/config.local.php.example](../app/config.local.php.example) | Template for the private configuration file |
| [app/robots.txt](../app/robots.txt) | Crawling instructions for search engines |

## PHP classes

For a request to `/g/{id}`, start with the route in `App.php`. Its group
handler checks access, obtains the relevant data through `Repo.php` and
renders `group.twig`. To change which member details are visible, review
the data selection and the template together.

| File in [app/src/](../app/src/) | Responsibility |
| --- | --- |
| [App.php](../app/src/App.php) | HTTP routes, sessions, CSRF checks, permissions and Twig rendering |
| [Config.php](../app/src/Config.php) | Environment defaults, data directory and local overrides |
| [Db.php](../app/src/Db.php) | SQLite connection, schema creation and migrations |
| [Repo.php](../app/src/Repo.php) | Queries and updates for users, groups, assignments and messages |
| [Draw.php](../app/src/Draw.php) | Randomly assigns recipients in a single circle |
| [I18n.php](../app/src/I18n.php) | Language detection and translated messages |
| [Mailer.php](../app/src/Mailer.php) | SMTP transport and plain-text mail delivery |
| [Releases.php](../app/src/Releases.php) | Version history and release notice selection |

## Templates, languages and assets

The files in [app/templates/](../app/templates/) are Twig templates.

| Files | Screen or action |
| --- | --- |
| `layout.twig` | Shared page layout, navigation, styles and notices |
| `login.twig`, `register.twig`, `profile.twig` | Account access and profile settings |
| `forgot.twig`, `reset.twig`, `admin-reset.twig` | Personal and administrator-assisted recovery |
| `home.twig` | My groups, invitations and the site administrator's overview |
| `new.twig`, `join.twig` | Create or edit a group and confirm membership |
| `group.twig`, `member.twig` | Group roster, wishes, draw results and member management |
| `contact.twig` | Group conversations with the organiser |
| `confirm.twig`, `message.twig` | Confirmations, errors and informational messages |
| `about.twig`, `history.twig` | Application information and release notes |

[app/lang/](../app/lang/) contains `en.php` (English), `lt.php` (Lithuanian),
`lv.php` (Latvian) and `ru.php` (Russian). Keep keys and placeholders in sync.
[app/assets/](../app/assets/) contains `favicon.png` and the `fonts/` directory.
The WOFF2 files for Fraunces, IBM Plex Mono and Lora sit beside their
[font licenses](../README.md#license).

## Tests and GitHub automation

| Path | Purpose |
| --- | --- |
| [app/phpunit.xml.dist](../app/phpunit.xml.dist) | PHPUnit bootstrap and test discovery |
| [app/tests/DrawTest.php](../app/tests/DrawTest.php) | Draw rules, privacy, accounts, translations and release checks |
| [app/tests/PrivateGroupsTest.php](../app/tests/PrivateGroupsTest.php) | Memberships, group isolation, invitations, recovery and upgrades |
| [.github/workflows/ci.yml](../.github/workflows/ci.yml) | Composer validation and install, PHP lint and PHPUnit |
| [.github/ISSUE_TEMPLATE/](../.github/ISSUE_TEMPLATE/) | `bug_report.md` and `feature_request.md` for opening issues |
| [.github/PULL_REQUEST_TEMPLATE.md](../.github/PULL_REQUEST_TEMPLATE.md) | Review checklist for pull requests |

## Shared agent instructions

Edit the root [AGENTS.md](../AGENTS.md). The following relative symlinks
keep the instructions in one place.

```text
CLAUDE.md                       → AGENTS.md
.github/copilot-instructions.md → ../AGENTS.md
.agents/AGENTS.md               → ../AGENTS.md
.claude, .codex, .copilot       → .agents
```

The `.github/` directory also contains workflows and templates, so it remains
a regular directory. This repository does not bundle agent skills.

## Generated files and private data

Composer creates `app/vendor/` and `app/composer.lock` locally. Git ignores
both. Docker Compose mounts the named volume `data` at `/data` inside the
application container. On other installations, check `SANTA_DATA_DIR` and
the [configuration guide](guide.md#configuration).

| Entry in the data directory | Contents |
| --- | --- |
| `santa.sqlite` | Accounts, memberships, wishes, assignments and messages |
| `sessions/` | PHP session files |
| `error.log` | Application errors |
| `config.local.php` | Optional private settings that override environment values |

Keep these files out of Git, bug reports and screenshots. Review the
[backup and upgrade notes](guide.md#data) before running a new version.
