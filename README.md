# SC Killboard

A killboard for Star Citizen: who destroyed whose ship, where, and in what. Player versus player only.

Kills arrive while you play. A small Windows app sits in the tray, reads the game's `Game.log` and its local telemetry as they are written, and reports each kill. Nothing is typed in and no log is ever uploaded: only the finished kill leaves the PC.

## How it fits together

| Part | Where | What it does |
| --- | --- | --- |
| Website | `app/`, `resources/js/` | Feed, pilots, organizations, leaderboards. Laravel 13 with Vue 3 pages (Inertia), rendered on the server first. Sign-in with Discord. |
| API of the app | `routes/app-api.php` | Receives kills. It is private to the Windows app: every copy gets its own token when its owner approves it on the website. There is no public API. |
| Windows app | `windows-app/` | The tray app. |

In production one machine on Fly.io runs everything (`docker/supervisord.conf`): Laravel Octane on FrankenPHP, the server-side rendering process (Node), the queue worker and the scheduler. The data is in Postgres, which also holds sessions, the queue and the pictures of the ships.

Ships are recognised by the name the game uses for them. `database/data/ships.json` holds those known when the site was built. New ships are looked up once a day, and at once when an unknown one appears in a kill, pictures included. So a new patch needs no release of the site.

## Run it locally

You need Docker, and PHP with Composer for the first step.

```bash
composer install
cp .env.example .env
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate --seed
./vendor/bin/sail npm install
./vendor/bin/sail npm run dev
```

The site is then at http://localhost. Ship pictures and player profiles are fetched by the queue worker:

```bash
./vendor/bin/sail artisan queue:work
```

"Sign in with Discord" needs an application of your own; `.env.example` says where to make one.

## Tests

```bash
./vendor/bin/sail test                 # PHP, on SQLite in memory
./vendor/bin/sail pint --test          # PHP code style
./vendor/bin/sail npm run typecheck    # pages
```

Production runs Postgres, so run the tests there too before changing a query or a migration:

```bash
./vendor/bin/sail bash -c 'DB_CONNECTION=pgsql DB_URL=postgresql://sail:password@pgsql/testing vendor/bin/pest'
```

The production image can be tried out locally. `scripts/smoke.sh <address>` checks a running copy from the outside and only reads, so it works against the live site as well. The job "Image" in `.github/workflows/ci.yml` shows the whole sequence.

## Deploy

A push to `main` runs all checks and then deploys to Fly.io (`.github/workflows/deploy.yml`), once the repository secret `FLY_API_TOKEN` is set. The same workflow can be started by hand. From a terminal:

```bash
fly deploy --ha=false
scripts/smoke.sh https://sc-killboard.com
```

`--ha=false` matters: the database allows few connections, and a second machine would use them up (`config/database.php`).

Once, for a new installation:

```bash
fly apps create sc-killboard
fly mpg create --name sc-killboard-db --region iad --plan Developer
fly mpg attach <cluster id> -a sc-killboard     # sets DATABASE_URL
fly secrets set -a sc-killboard APP_KEY="$(php artisan key:generate --show)" DISCORD_CLIENT_ID=... DISCORD_CLIENT_SECRET=...
```

The Discord application needs the redirect `https://sc-killboard.com/sign-in/discord/callback`.

A command on the live machine: `fly ssh console -C "artisan migrate:status"`.

### Domain

The DNS of sc-killboard.com is at Cloudflare, with the cloud symbol grey ("DNS only"). `fly certs setup sc-killboard.com` and `fly certs setup www.sc-killboard.com` print the records; Fly issues and renews the certificates by itself. To switch Cloudflare's proxy on, first set SSL/TLS to "Full (strict)": with "Flexible" the site redirects in circles.

`KILLBOARD_OTHER_HOSTS` in `fly.toml` lists the other addresses, which lead to `APP_URL`.

### Backups

Every 15 minutes `database:backup` puts a copy of the database into a private bucket in Cloudflare R2, away from Fly. `.github/workflows/backup-check.yml` looks every day whether that works; if not, GitHub sends an e-mail. Fly keeps its own daily backup as well.

To set it up, once, in Cloudflare under R2 object storage:

1. Create the bucket `sc-killboard-backups`.
2. In its settings, add an object lifecycle rule that deletes objects after 28 days (the privacy page promises 30), and a bucket lock rule of 7 days, so that nobody can delete or overwrite fresh copies, not even with the site's key.
3. Under "Manage API tokens", create an account token with "Object Read & Write" for this bucket only.
4. Run `fly secrets import -a sc-killboard`, paste these lines with the values Cloudflare shows, and end with Ctrl+D:

```
BACKUP_ENDPOINT=https://<account id>.r2.cloudflarestorage.com
BACKUP_ACCESS_KEY_ID=<access key id>
BACKUP_SECRET_ACCESS_KEY=<secret access key>
```

To go back to a copy, pick its name in the bucket. The present state is copied first, and ship pictures are fetched again afterwards:

```bash
fly ssh console --pty -C "artisan database:restore killboard-2026-12-24-181500.dump"
```

If the database itself is gone, create and attach a new one, deploy, and add `--force`. 

Whatever was taken back since that copy is there again: accounts banned or deleted, PCs disconnected, false reports removed, pilots removed or released. Do it once more, above all after going back because of false kills.

A bigger database: Fly's dashboard, Managed Postgres, `sc-killboard-db`, Settings, "Update Configuration". The address stays the same. From "Basic" on, Fly keeps backups for 10 days and can go back to any moment.

### Without telemetry

Kills always come from Game.log; the game's telemetry only adds the ship flown and a more exact place. Should CIG take it away from players, this makes every app leave it alone within the hour, without an update:

```bash
fly secrets set -a sc-killboard KILLBOARD_LOG_ONLY=true
```

### False kills and removal requests

```bash
fly ssh console -C "artisan reports:remove 123 --ban"     # everything the account behind kill 123 reported
fly ssh console -C "artisan pilots:release Some_Pilot"    # a pilot the wrong account has
fly ssh console -C "artisan pilots:remove Some_Pilot"     # somebody who wants to be taken off the board
```

## License

MIT

This is an unofficial Star Citizen fan project, not affiliated with the Cloud Imperium group of companies.
