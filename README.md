# SC Killboard

[![CI](https://github.com/enigm4ticcode/sc-killboard/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/enigm4ticcode/sc-killboard/actions/workflows/ci.yml?query=branch%3Amain)
[![CodeQL](https://github.com/enigm4ticcode/sc-killboard/actions/workflows/codeql.yml/badge.svg?branch=main)](https://github.com/enigm4ticcode/sc-killboard/actions/workflows/codeql.yml?query=branch%3Amain)
[![Website](https://img.shields.io/website?url=https%3A%2F%2Fsc-killboard.com&label=sc-killboard.com&up_message=online&down_message=offline)](https://sc-killboard.com)
[![Windows app](https://img.shields.io/github/v/release/enigm4ticcode/sc-killboard?filter=windows-v*&label=Windows%20app)](https://github.com/enigm4ticcode/sc-killboard/releases/latest)
[![Downloads](https://img.shields.io/github/downloads/enigm4ticcode/sc-killboard/total?label=downloads)](https://github.com/enigm4ticcode/sc-killboard/releases)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/enigm4ticcode/sc-killboard/badge)](https://scorecard.dev/viewer/?uri=github.com/enigm4ticcode/sc-killboard)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18387/badge)](https://www.bestpractices.dev/projects/18387)
[![Licence](https://img.shields.io/github/license/enigm4ticcode/sc-killboard)](LICENSE)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-informational)](composer.json)
[![PHP 8.6](https://img.shields.io/badge/PHP-8.6-informational)](Dockerfile)
[![Go 1.27](https://img.shields.io/badge/Go-1.27-informational)](windows-app/go.mod)
[![Stars](https://img.shields.io/github/stars/enigm4ticcode/sc-killboard)](https://github.com/enigm4ticcode/sc-killboard/stargazers)
[![Open issues](https://img.shields.io/github/issues/enigm4ticcode/sc-killboard)](https://github.com/enigm4ticcode/sc-killboard/issues)
[![Last commit](https://img.shields.io/github/last-commit/enigm4ticcode/sc-killboard/main)](https://github.com/enigm4ticcode/sc-killboard/commits/main)

A killboard for Star Citizen: who destroyed whose ship, where, and in what. Player versus player only.

Kills arrive while you play. A small Windows app sits in the tray, reads the game's `Game.log` as it is written, and reports each kill. Nothing is typed in and no log is ever uploaded: only the finished kill leaves the PC.

Is it safe to use? [SECURITY.md](SECURITY.md#what-the-app-does-to-stay-safe) lists what the app reads, writes and sends, how to check the installer you downloaded, and how to report a security problem privately, and [docs/security-model.md](docs/security-model.md) how the site and the app are kept safe. To help, see [CONTRIBUTING.md](CONTRIBUTING.md). [GOVERNANCE.md](GOVERNANCE.md) says who decides, the [Code of Conduct](CODE_OF_CONDUCT.md) holds for everybody here, and the [roadmap](ROADMAP.md) says what is planned for the next year.

## How it fits together

[docs/architecture.md](docs/architecture.md) goes into more depth: how a kill travels from the game to a page, and where each part lives.

| Part | Where | What it does |
| --- | --- | --- |
| Website | `app/`, `resources/js/` | Feed, pilots, organizations, leaderboards, a feedback page, and admin pages for the people who run it. Laravel 13 with Vue 3 pages (Inertia), rendered on the server first. Sign-in with Discord. |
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

The site is then at http://localhost. Ship pictures and player profiles are fetched by the queue worker, which also posts in Discord:

```bash
./vendor/bin/sail artisan queue:work --queue=default,discord,profiles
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

The Discord application needs the redirect `https://sc-killboard.com/sign-in/discord/callback`. That one address serves the sign-in and the choice of a channel for kills or for the log, so nothing else has to be set up in Discord's developer portal, and no bot.

A command on the live machine: `fly ssh console -C "artisan migrate:status"`.

### Domain

The DNS of sc-killboard.com is at Cloudflare, with Cloudflare's proxy on (the orange cloud). `fly certs setup sc-killboard.com` and `fly certs setup www.sc-killboard.com` print the records; Fly issues and renews its certificates by itself. Cloudflare's SSL/TLS mode must be "Full (strict)": with "Flexible" the site redirects in circles.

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

Everything in the database is replaced, or nothing if any of it fails. A copy from before a newer release works too: tables that release added go, and the site then adds what is missing.

Whatever was taken back since that copy is there again: accounts banned or deleted, admins removed, PCs disconnected, channels in Discord stopped, false reports removed, pilots removed or released. Do it once more, above all after going back because of false kills.

A bigger database: Fly's dashboard, Managed Postgres, `sc-killboard-db`, Settings, "Update Configuration". The address stays the same. From "Basic" on, Fly keeps backups for 10 days and can go back to any moment.

### Pilot pictures

The site keeps its own small copies of pilot pictures and organization emblems in a public bucket in Cloudflare R2, and pages show only those: a browser never asks RSI for a picture. A copy is made when a pilot's profile is looked up. That happens when a new report names the pilot, at most once in 30 days, and when somebody verifies the pilot; nothing looks at a profile by itself. A copy is made again only when the profile names another picture. The old file is deleted a quarter of an hour later, when no list on the site names it any more, and the file of a pilot who is removed from the board at once.

A deleted file is gone from the bucket, but not from a browser that has loaded it, and Cloudflare's cache may go on handing it out to somebody who has its address. The files tell that cache to keep them for a day at most (`s-maxage`); to end it at once, purge the file's address in Cloudflare's dashboard.

Everything the site asks of RSI in the background keeps one pace, 10 requests in a minute of the clock for all machines together (`KILLBOARD_RSI_REQUESTS_PER_MINUTE`). A person who verifies a pilot takes a turn too, without waiting for it, and people alone may ask as often again: RSI gets 20 requests in a minute at the very most, and where one minute ends and the next begins, for a few seconds, what two minutes allow. When RSI answers "too many requests" or "service unavailable", the site asks it nothing for as long as RSI says, and for 15 minutes at least; the look-ups wait in the queue.

When RSI refuses (401 or 403) three different pictures in a row, the site asks for no picture for 15 minutes, then for an hour, then for a day at a time, until RSI sends one again, and the log says so each time. The same goes for profile pages, except that they are asked for again after an hour at the latest, because somebody may be waiting to verify a pilot. Only what was refused waits: refused pictures stop no look-up, and neither stops the status page or the ship list. One refused picture or profile alone starts no break.

A copy goes when the profile names no picture any more, when RSI answers "not found" or "gone" for it, and when what RSI sends is a picture the site cannot use. A picture that RSI fails to send for any other reason keeps the copy it has, and its address is left alone for an hour, then a day, then a week, then a month at a time. A picture on a host that is not among `pictures.hosts` in `config/killboard.php` is not asked for and keeps its copy as well; the log names that host once a day, and once the host is added there the picture is fetched. `pictures:catch-up` runs every minute while something waits: it copies the pictures from before this was set up, three a minute.

To set it up, once, in Cloudflare under R2 object storage:

1. Create the bucket `sc-killboard-pictures` and, in its settings, connect the custom domain `img.sc-killboard.com`. With other names, set `PICTURES_BUCKET` and `PICTURES_URL` in `fly.toml`.
2. Under "Manage API tokens", create an account token with "Object Read & Write" for this bucket only.
3. Run `fly secrets import -a sc-killboard`, paste these lines with the values Cloudflare shows, and end with Ctrl+D:

```
PICTURES_ENDPOINT=https://<account id>.r2.cloudflarestorage.com
PICTURES_ACCESS_KEY_ID=<access key id>
PICTURES_SECRET_ACCESS_KEY=<secret access key>
```

Without these three the site runs, asks nobody for a picture and shows every pilot with RSI's default picture and every organization with the first letter of its name. `PICTURES_ENDPOINT` is the address of the account and nothing else: with `https://` before it and without the bucket's name after it. Written another way, no picture is copied, and the log and `artisan pictures:catch-up` say so. The bucket needs no lifecycle rule and must have no bucket lock: the site deletes a copy itself when nobody on the board shows it any more.

### Installers for the Microsoft Store

The Microsoft Store takes an installer only from an address that answers with the file itself, and a release's address on GitHub leads on to another one. So the site copies the installer of each newest release into the bucket of the pilot pictures, within ten minutes of its publication, once it matches the SHA-256 that GitHub computed for it. This is the address to give in Partner Center:

```
https://app.sc-killboard.com/SC-Killboard-Setup-<version>.exe
```

The Store goes on downloading a version from that address for as long as it offers it. The site never replaces or deletes such a file; do not delete one by hand while the Store points to it. Without the bucket nothing is copied.

To set it up, once: in Cloudflare under R2 object storage, open the bucket `sc-killboard-pictures`, and in its settings connect a second custom domain, `app.sc-killboard.com`. The keys of the pilot pictures serve for this too.

**The Store does not notice a release by itself: every release of the app needs a submission of its own.** Otherwise people keep getting the old version from the Store. An installed app updates itself, wherever it came from.

1. Wait until the release is out and the address above answers for the new version.
2. In [Partner Center](https://partner.microsoft.com/dashboard), open SC Killboard, start an update and go to "Packages". Add a package with the new address; the architecture (x64), the parameter for a silent installation (`/S`), the type (EXE), the return codes and the languages stay as they were. Then remove the package of the old version.
3. When the window or the texts changed, bring the pictures and descriptions of all nine languages up to date.
4. Submit it. Microsoft checks it, usually within a few days.
5. Leave the old installer where it is until the Store offers the new one.

### Admin pages, feedback and the log

What people send on `/feedback` becomes a thread of its own in a forum of yours in Discord. The log of what happens with accounts goes to another channel of yours. Both are set up on the admin pages, once, after the deploy that brings them:

1. With an account on the site, make it the first admin, by the name of one of its pilots or by its number: `fly ssh console --pty -C "artisan accounts:admin Your_Pilot"`. `--remove` takes that away again.
2. Sign in on the site. Your account page now has a link to the admin pages, `/admin`. They send you to Discord once more when your last sign-in in this browser is over 12 hours old.
3. Open `/admin/discord`. For feedback, make a channel of the type "Forum" in your Discord server, then a webhook in its settings under "Integrations", and paste the webhook's address. The site posts a first thread, and what was sent before follows.
4. For the log, press the button there and choose a server and a channel on Discord's page. Take one that only admins can read.

Whoever has the address of a webhook can post in its channel. The site stores it encrypted and never shows it again; do not keep it anywhere else.

To have somebody help you, look them up under `/admin` and make them a sub-admin on their page. A sub-admin can look up accounts and kills, ban, and take bans back. They cannot remove anything, choose admins, or read the feedback and the log. Full admins are made with the command only.

The log keeps the numbers of accounts and no names, and is deleted after a year. What was posted in Discord stays there until you delete it. That goes for feedback too: when somebody deletes their account, their feedback is gone here and not there.

### Game.log only

Kills come from Game.log, and so do their ships and places. The game's telemetry is not used. The app has code that reads it, which could add the ship flown and a more exact place more often, but the site keeps that switched off in every app until Cloud Imperium Games has made clear whether a tool may send facts from telemetry to a site like this one. The terms of use name Game.log as the only source, and neither the site nor the app mentions telemetry.

Should CIG allow it: change the terms and their date, so that everybody is asked again ([docs/architecture.md](docs/architecture.md#who-has-agreed-to-the-terms-of-use)), [docs/security-model.md](docs/security-model.md) and this section, announce it on the site, and then set `KILLBOARD_LOG_ONLY=false` with `fly secrets set`. The apps follow within the hour, without an update.

### False kills and removal requests

The admin pages do the first four of these too; the last two are commands only.

```bash
fly ssh console -C "artisan reports:suspicious --days=7"       # the accounts answerable for the most suspicious kills
fly ssh console --pty -C "artisan accounts:ban 45 --for=7d"    # for a week nothing counts that account 45 or its pilots report, and the pilots' kills are hidden
fly ssh console --pty -C "artisan accounts:unban 45"           # takes that back
fly ssh console --pty -C "artisan reports:remove 123 --ban"    # everything the account behind kill 123 reported, and bans it for good
fly ssh console -C "artisan pilots:release Some_Pilot"         # a pilot the wrong account has
fly ssh console --pty -C "artisan pilots:remove Some_Pilot"    # somebody who wants to be taken off the board
```

`--for` is `1d`, `3d`, `7d`, `14d`, `30d`, `90d`, `180d`, `365d` or `forever`; without it the ban is for good. For somebody who is banned already, `accounts:ban` changes how long, from now on.

`reports:suspicious` is a list of where to look, not a verdict: open the kills and the pilot's page before you ban anybody. What it shows is for the owner and the admins only.

A ban is on the account and on its pilots. Nobody can report as such a pilot with another account. The pilots' kills are hidden from the killboard until the ban ends, and then they are back. Meanwhile the pilots' pages say that they are banned. To remove false kills for good, use `reports:remove` or the account's page under `/admin`. The person can still sign in, and reads on every page and in the app when the ban ends. When they delete the account, its number at Discord and its pilots stay until the ban is over, or they could just sign in again.

If a banned account had somebody else's pilot, that player verifies the pilot on the site and can go on. The log then says that the pilot or its game number comes from a banned account: look at both, because it can also be the banned person under a new name. If the app still tells the player that the pilot is banned, `pilots:release` gives it free. That also shows the kills again that the banned account had reported as this pilot: delete those on the account's page under `/admin`.

`pilots:remove` takes a pilot's name off the board. What the site has posted in Discord channels stays there; whoever runs the channel can delete it.

## License

MIT, in [LICENSE](LICENSE). It covers this project's own code and texts. Star Citizen's names, logos and pictures, the "Made by the Community" logo in `public/images/made-by-the-community.webp`, and RSI's picture for pilots without one in `public/images/pilot-without-picture.webp`, belong to the Cloud Imperium group of companies. The site uses them as CIG's fankit agreement allows, and the MIT License does not cover them.

This is an unofficial Star Citizen fan project, not affiliated with the Cloud Imperium group of companies.
