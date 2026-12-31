# Security policy

## Reporting a vulnerability

Email [info@eacode.lv](mailto:info@eacode.lv) with the subject
`Secret Santa security report`. Please keep security reports out of public
issues and pull requests.

Include the affected version or commit, the impact, and steps to reproduce
with synthetic accounts on a local instance. Indicate which roles and groups
are involved. Omit real invitations, cookies, passwords, reset links, database
files, email addresses and private messages. If sensitive material is needed,
ask for a secure transfer method first.

Please coordinate disclosure with the maintainer. Only test installations
you control or have explicit permission to assess.

## Supported code

Security fixes target the current `main` branch. Older releases do not have
a separate maintenance branch. Review the [upgrade notes](docs/guide.md#data)
before changing versions.

## Hosting

Restrict access to the data directory, backups and logs. URLs in access logs
can contain registration, invitation or recovery tokens. Keep the application
behind HTTPS and disable the organiser link when you no longer need it.
