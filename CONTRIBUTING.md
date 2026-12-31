# Contributing to Secret Santa

Start with the [local setup](README.md#try-it-locally). Use synthetic groups,
addresses and wishes. Keep real invitations, personal data and credentials
out of issues, screenshots and commits.

## Before opening a pull request

1. Search for an existing issue. Describe the expected behaviour and a small
   example. Send sensitive findings through the [security policy](SECURITY.md).
2. Work on a focused branch. Write documentation and comments in English.
   Keep UI strings in `app/lang/` with matching keys and placeholders in
   English, Latvian, Lithuanian and Russian.
3. Add a regression test for a bug or a behaviour change. For schema changes,
   exercise an upgrade from a previous schema with synthetic data.
4. Run the checks below. Include the results and any checks you skipped in
   the pull request. Add phone and desktop screenshots for visual changes.

## Checks

From the repository root with Compose running, run the same PHP version as CI.

```bash
docker run --rm -v "$PWD/app:/app:ro" -w /app composer:2 validate --no-check-publish --no-check-lock
docker compose exec -T santa sh -c 'find src bin tests lang -name "*.php" -print0 | xargs -0 -n1 php -l && php -l index.php'
docker compose exec -T santa vendor/bin/phpunit --do-not-cache-result
```

For changes to invitations, draws or permissions, try three accounts in separate
browser sessions. Confirm that each person sees only their own recipient and
that switching groups cannot expose another group's messages. Check the
owner's confirmation step and inspect notifications in Mailpit.

## Review and licensing

Explain the user-visible effect and mention any migration or recovery steps.
Keep discussion respectful and focused on the change. Submit only material you
have permission to share under the [MIT License](LICENSE). Identify third-party
assets and include their original license notices.
