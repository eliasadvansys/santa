# Secret Santa

Run a private gift exchange for family, friends or colleagues on your own server.
One account can join several groups, each with its own name, wish list and conversations.

**PHP 8.5 · Twig · SQLite**
Available in English, Latvian, Lithuanian and Russian.

## How a draw works

1. Create a group, set an optional budget and date, and invite people by link or email.
2. Each person confirms their name and adds a wish or asks for a surprise.
3. Once at least three people are ready and everyone taking part has answered,
   the organiser starts the draw. Everyone gives and receives exactly one gift.
4. Sign in to see your recipient, ask an anonymous question or mark a gift as bought.

Email notifications never name a recipient or quote a wish. For disputes,
the group owner can reveal individual assignments after confirmation.
The database contains assignments and wishes, so choose a host you trust.

## Try it locally

Install Git, Docker with Compose and OpenSSL. Run these commands in a shell
on Linux or macOS.

```bash
git clone https://github.com/eliasadvansys/santa.git
cd santa
docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp \
  -v "$PWD/app:/app" -w /app composer:2 install
export SANTA_ORGANIZER_TOKEN="$(openssl rand -hex 24)"
docker compose up -d
```

Open `http://localhost:8002/<token>` in your browser, replacing `<token>`
with the local value of `SANTA_ORGANIZER_TOKEN`. Keep that URL private.
The ordinary [login page](http://localhost:8002/) does not offer open registration.

Create a group and use two other browser profiles to accept the invitation.
[Mailpit](http://localhost:8025/) captures local email. No SMTP account is required.
After creating your account, disable the organiser link with
`unset SANTA_ORGANIZER_TOKEN` followed by `docker compose up -d`.

```bash
docker compose exec -T santa vendor/bin/phpunit --do-not-cache-result
docker compose down
```

The named Docker volume keeps your local database between runs.
The Compose setup is for local development. Read the
[hosting and upgrade guide](docs/guide.md) before using real participant data.

## Project resources

- [Documentation index](docs/README.md)
- [Repository structure and file guide](docs/structure.md)
- [Configuration](docs/guide.md#configuration) and [group permissions](docs/guide.md#how-groups-work)
- [Data, backups and migrations](docs/guide.md#data)
- [Known limitations](docs/guide.md#limitations)
- [Contributing and testing](CONTRIBUTING.md)
- [Private security reports](SECURITY.md)

## License

The application is available under the [MIT License](LICENSE).
The bundled [Fraunces](app/assets/fonts/OFL-Fraunces.txt),
[IBM Plex Mono](app/assets/fonts/OFL-IBMPlexMono.txt) and
[Lora](app/assets/fonts/OFL-Lora.txt) fonts retain their SIL Open Font
License 1.1 terms. Composer packages retain their respective licenses.
