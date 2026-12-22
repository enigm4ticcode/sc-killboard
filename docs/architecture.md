# How SC Killboard is built

This page is for you if you want to change the code. It says what the parts are, how a kill
travels from the game to a page, and where each part lives in the repository.
[README.md](../README.md) says how to run the site and its tests, [CONTRIBUTING.md](../CONTRIBUTING.md)
how a change gets in, and [security-model.md](security-model.md) what the site and the app
promise about security, and why the promises hold.

A few words first. The game is Star Citizen. The app is the Windows tray app in
[`windows-app/`](../windows-app/). A report is what one app sends about one destroyed ship. A
kill is what the site makes of all the reports about the same ship. A pilot is a name in the
game; an account is a person who signed in with Discord. One account can report as several
pilots.

## The parts

| Part | Where | What it does |
| --- | --- | --- |
| Website | [`routes/web.php`](../routes/web.php), [`app/Http/Controllers/`](../app/Http/Controllers/), [`resources/js/`](../resources/js/) | The feed, pilots, organizations, ships, places, rankings, search, the account page and the page that connects an app. Laravel 13 with Vue 3 pages through Inertia 3. Pages are rendered on the server first, by a small Node process. Sign-in is with Discord. |
| The app's API | [`routes/app-api.php`](../routes/app-api.php), [`app/Http/Controllers/Api/`](../app/Http/Controllers/Api/) | Six routes under `/api/app/v1`, private to the Windows app: connect a PC, fetch its token, ask for the newest app, read or end the session, and send kills. There is no public API. |
| Small public answers | [`routes/stateless.php`](../routes/stateless.php) | `/live` (which version of the board's first page is the newest), ship pictures, the sitemaps and the health checks. No session and no cookies. |
| Windows app | [`windows-app/`](../windows-app/) | Written in Go. Reads `Game.log` and, while the game runs, the game's telemetry on the same PC. Sends each finished kill to the site. The window is a small Vue page drawn by WebView2 (Wails 3). |
| Background work | [`routes/console.php`](../routes/console.php), [`app/Jobs/`](../app/Jobs/), [`app/Console/Commands/`](../app/Console/Commands/) | A queue worker and a scheduler: ships, places, pilots' profiles and pictures, the newest app release, the game's server status, backups and clean-up. |
| Database | [`database/migrations/`](../database/migrations/) | Postgres. It holds the data, and also the sessions, the queue, the shared cache and the ship pictures. |

In production one machine on Fly.io runs everything
([`docker/supervisord.conf`](../docker/supervisord.conf)): the web server (Laravel Octane on
FrankenPHP, port 8080), the server-side rendering process (Node, on `127.0.0.1` only), the
queue worker and the scheduler. The database is Fly Managed Postgres
([`fly.toml`](../fly.toml)). Copies of the database and the site's own copies of pilot pictures
are kept in Cloudflare R2.

```text
 Player's PC                                    sc-killboard.com: one Fly.io machine
 -----------                                    ------------------------------------
 Star Citizen                                   web server: Laravel Octane on FrankenPHP
   Game.log ----------------.                     pages <----------- browsers, HTTPS
   telemetry, 127.0.0.1 ----+                     app API <--.
                            v                     checks: token, PC signature,
 SC Killboard app                                 rate limits, version, every field
   tracker -> queue.json -- HTTPS, token and     |
                            Ed25519 signature ---'
                                                  KillIngestor -> KillMerger -> Standings
   updates <-- GitHub releases of this            -> Board (page caches)
               repository, SHA-256 checked
                                                queue worker and scheduler
                                                server-side rendering (Node, 127.0.0.1)
                                                    |
                                                    v
                                                Postgres (Fly Managed Postgres)
                                                Cloudflare R2: backups, pilot pictures
```

## How a kill travels from the game to a page

1. **The app finds the game.** It looks in the folders the RSI Launcher's log names and in the
   usual folders on each fixed or removable drive
   ([`internal/game/system_windows.go`](../windows-app/internal/game/system_windows.go)). Of the
   channel folders `LIVE`, `HOTFIX`, `PTU`, `EPTU` and `TECH-PREVIEW` it takes the one whose
   `Game.log` was written last ([`internal/game/install.go`](../windows-app/internal/game/install.go)),
   unless the person picked a file or folder by hand.
2. **It reads `Game.log` as the game writes it.** Twice a second it opens the file, reads what
   is new and closes it again
   ([`internal/gamelog/tailer.go`](../windows-app/internal/gamelog/tailer.go)). The game starts a
   new `Game.log` for each session and moves the finished one into `logbackups`, but it names the
   pilot and the channel only when it starts. An app that starts later therefore reads first the
   finished logs since the game's start, oldest first, and then `Game.log` from its beginning. It
   looks through 60 of them at most, and leaves them all alone when it cannot tell where this run
   of the game began: another run may have had another pilot. For the same reason it waits, for ten
   minutes at most, while a running game is still starting and has not named the pilot yet. The
   parser
   ([`internal/gamelog/parser.go`](../windows-app/internal/gamelog/parser.go)) keeps the few
   lines the board needs: who plays, the game's version and channel, the game mode, destroyed
   vehicles, lines about the place, and leaving the pilot seat. Every other line is dropped
   unread.
3. **It reads the telemetry while the game runs.** The app connects to the game at
   `127.0.0.1:2942`, on this PC only, and reads one frame every half second at most
   ([`internal/telemetry/client.go`](../windows-app/internal/telemetry/client.go)). Telemetry
   adds the ship the pilot flew and a more exact place. Kills always come from `Game.log`. When
   the telemetry does not answer for two minutes in a game that has loaded, the app stops
   asking: until the game ends when it is not switched on, and until the person asks again when
   it is. A game that refuses the passphrase does answer, and the app says that a restart of the
   game helps. When `user.cfg` and the game's options hold different ones, the app tries both,
   each once. The person can choose to use `Game.log` alone, and so can the site for every app
   at once, with `KILLBOARD_LOG_ONLY` (README, "Without telemetry").
4. **The tracker makes reports.** [`internal/tracker/tracker.go`](../windows-app/internal/tracker/tracker.go)
   joins the log and the telemetry by time. A destroyed ship becomes a report when it was
   destroyed for good, was not removed by the game itself, belonged to a player, was credited to
   a player other than its owner, and blew up in the persistent universe, not in Arena Commander
   or the menu. A report waits a moment for the lines that name the place and that say whether
   the pilot had let go of the ship's controls. When the game credits a ship to the pilot at
   this PC, and that pilot let go of its controls up to 150 seconds before it blew up, the report
   carries the mark `at_controls`, and the site keeps the ship off the board. Each report has a
   key: the SHA-256 of the server, the vehicle's number and the time.
5. **The queue keeps the reports on disk.** [`internal/queue/`](../windows-app/internal/queue/)
   writes them to `queue.json` in `%APPDATA%\SC Killboard`, replacing the file in one step, and
   sends them at once: up to 50 in a request, all of the same pilot, server and game version.
   When the site cannot be reached, it tries again after 2 seconds, then waits longer, up to 5
   minutes. Kills older than 15 days are given up: the site takes none older than 14.
6. **The request is signed.** `POST /api/app/v1/kills` carries the token as a bearer token and
   the header `X-Killboard-Signature`: an Ed25519 signature, made with the key of this PC, of
   `sc-killboard-app-v1`, the method, the path and the SHA-256 of the body
   ([`internal/api/sign.go`](../windows-app/internal/api/sign.go)).
7. **The site checks it, in this order.** The web server takes a body of 1 MB at most
   ([`docker/octane/Caddyfile`](../docker/octane/Caddyfile)). Then the token, which must be
   allowed to report kills (Sanctum); the signature
   ([`VerifyAppSignature`](../app/Http/Middleware/VerifyAppSignature.php)); 120 requests a
   minute for each account ([`RateLimitServiceProvider`](../app/Providers/RateLimitServiceProvider.php));
   the app's version, which must not be below the minimum
   ([`AppVersion`](../app/Services/Kills/AppVersion.php)); at most 50 kills; and every field
   against its rule ([`KillReportRequest`](../app/Http/Requests/KillReportRequest.php)). When the
   site asks the app to send the rest later, the app keeps it and does.
8. **The ingestor records the reports.** [`KillIngestor`](../app/Services/Kills/KillIngestor.php)
   applies every rule of the board again: nothing the app says is taken on trust. The pilot in
   the report becomes the account's pilot when nobody has it yet; an account may have five
   pilots that are not verified. A pilot that belongs to another account is refused with a link
   to the page that verifies pilots ([`Pilots`](../app/Services/Kills/Pilots.php)), and so is a
   game number that belongs to a pilot of another account. A pilot who comes with a new name and
   the number they had keeps their kills and losses: they move to the new name. Reports about
   the same vehicle on the same server within 10 minutes are about the same kill. One request at
   a time works on a vehicle, and an account has one report about each kill.
9. **The merger makes the kill.** [`KillMerger`](../app/Services/Kills/KillMerger.php) builds the
   kill from its stored reports, so it can be built again when a report is removed. It
   decides who destroyed whose ship, the ships and the place. A kill is confirmed when the
   killer's own app and the victim's own app have both sent it, from two accounts.
   [`Standings`](../app/Services/Kills/Standings.php) then holds every kill, confirmed or not,
   against automatic limits that catch made-up kills, and marks what is over them as suspicious.
   How they work is not described in these documents, on purpose.
10. **The pages show it.** The app hears for each kill whether it was recorded, confirmed, a
    duplicate or ignored, and gets the kill's address. [`Board`](../app/Services/Board.php)
    refreshes the cached data of the pages that changed. Open pages ask `/live` every 30 seconds
    for the version of the board's first page and reload their list only when it changed
    ([`useLive.ts`](../resources/js/composables/useLive.ts)). The feeds list every kill on the
    board, those of test servers with a label.

Everything the pages count comes from the servers `LIVE` and `HOTFIX`
([`Kill`](../app/Models/Kill.php)):

- **Total**: every kill on the board, confirmed or not, suspicious or not. **Confirmed**: those
  that are confirmed and not suspicious. Pilots, organizations and ships show both, for kills and
  for losses, and places show both for the kills there. Their lists count the total.
- **Two leaderboards**: one for unconfirmed kills and one for confirmed ones. Each kill is on one
  of them at most, and a suspicious one is on neither. An unconfirmed kill is what one side alone
  has reported, and the page says so.

The rankings are the expensive part. They are kept for a minute and built again after the answer
was sent. An unconfirmed kill, which one person can make and take back alone, never has them
built sooner. Counting every kill of all time grows with the board; counters that are kept day by
day are planned for a million kills.

The rules of the board are in two places on purpose: the tracker filters on the PC, and the
ingestor applies them again on the site. A change to one needs the same change in the other.
The fields of a report are an agreement between [`KillReportRequest`](../app/Http/Requests/KillReportRequest.php)
and [`internal/api/types.go`](../windows-app/internal/api/types.go); the tests on both sides
check it.

## How an app gets connected

Nobody types a password into the app. The person approves a short code in the browser instead
([`AppLinkController`](../app/Http/Controllers/Api/AppLinkController.php),
[`ConnectAppController`](../app/Http/Controllers/ConnectAppController.php)).

1. The person presses Connect in the app. The app makes an Ed25519 key pair for this PC
   ([`internal/api/sign.go`](../windows-app/internal/api/sign.go)) and sends
   `POST /api/app/v1/links` with the PC's name, its own version and the public half of the key.
2. The site makes a link that lasts 15 minutes. It has a secret device code for the app (32
   random bytes, kept on the site only as a SHA-256 hash) and a short code for the person, such
   as `KRT-4827`: three letters without vowels and four digits without 0 and 1.
3. The app opens the connect page in the browser. The person signs in with Discord if they have
   not, and the page asks "Connect this PC?". It shows the code, which the app shows too, and
   the PC's name. The person presses "Yes, connect it". Only one account can approve a code.
4. Meanwhile the app asks `POST /api/app/v1/links/token` every 3 seconds. Once the code is
   approved, the site deletes the link and hands out a token, once: a Sanctum token named after
   the PC, allowed only to report kills, with the public half of the PC's key stored beside it.
5. The app keeps the token and the secret half of the key together in Windows' Credential
   Manager, under the site's host name ([`internal/secret/`](../windows-app/internal/secret/)).
   From then on every request carries the token and is signed with the key.

The account page lists the connected PCs, with when each was connected and last used, and can
disconnect each one. The app's own "Disconnect" deletes what it keeps and asks the site to
delete the token (`DELETE /api/app/v1/session`).

## How the app stays up to date

1. A tag such as `windows-v1.2.3` starts [`.github/workflows/windows-app.yml`](../.github/workflows/windows-app.yml).
   It takes only a tag on a commit of `main`. It builds the installer, installs, starts and
   uninstalls it on Windows, and publishes that very file as a GitHub release, with its
   `.sha256` file. The release's notes say `Update: optional` or `Update: forced`.
2. Every ten minutes the site asks GitHub for the newest releases
   ([`AppReleases`](../app/Services/AppReleases.php)). It takes a release only when it is
   published, is not a pre-release, has a tag `windows-v` and three numbers, and has the
   installer `SC-Killboard-Setup-<version>.exe` with the SHA-256 that GitHub computed for it.
   The same job has the newest installer copied into the site's public bucket, for the Microsoft
   Store (README, "Installers for the Microsoft Store"). The app does not use that copy.
3. Any app can ask `GET /api/app/v1/release`, without a token. The answer names the newest
   version, its installer, the installer's SHA-256 and the oldest version that may still report
   kills. That minimum is `KILLBOARD_APP_MINIMUM_VERSION` in [`fly.toml`](../fly.toml), or the
   newest forced release when that is higher, and never above the newest release.
4. The app asks 15 seconds after it starts, then every 6 hours, and at once when the site
   refuses its version or an update fails
   ([`internal/engine/update.go`](../windows-app/internal/engine/update.go)).
   When the person presses Update, it downloads the installer only from this repository's
   releases on GitHub, checks the SHA-256 as the file arrives, and deletes a file that does not
   match ([`internal/update/`](../windows-app/internal/update/)). A download that brings nothing
   for 30 seconds is given up, and the person can try again. It then starts the installer
   without questions. The installer needs no administrator rights: it closes the app, puts the
   new version in place and starts it. When Windows does not let it replace the program, it
   starts the old version again and says that it failed.
5. An app below the minimum version sends nothing and stops following the game. It keeps its
   kills on disk and shows only the update. The new version reads the logs since the game's
   start, as in step 2 of "How a kill travels", and sends the kills.

## Pictures of ships and pilots

**Ships.** A ship is known by the name the game uses for it, its class name.
[`database/data/ships.json`](../database/data/ships.json) holds the ships known when the site was
built. A class name nobody has seen gets an entry the moment it is reported
([`ShipCatalog`](../app/Services/Ships/ShipCatalog.php)). Its name, size and picture are looked up
in the background, from the Star Citizen Wiki's API, the wiki itself and RSI's ship matrix
([`ShipSource`](../app/Services/Ships/ShipSource.php)). At most 50 new ships a day are looked up
because of reports; `ships:sync` looks again every night.
[`ShipPictures`](../app/Services/Ships/ShipPictures.php) downloads a picture only from the hosts
listed in [`config/killboard.php`](../config/killboard.php), only over HTTPS, and keeps two small
WebP copies in the database. `/ship-images/<hash>-small.webp` and `-large.webp` serve them
([`ShipImageController`](../app/Http/Controllers/ShipImageController.php)); after the first
request the web server serves the file from the machine's disk.

**Pilots and organizations.** A pilot's picture and main organization come from their public
RSI profile ([`RefreshPlayerProfile`](../app/Jobs/RefreshPlayerProfile.php),
[`CitizenPage`](../app/Services/Rsi/CitizenPage.php)). A profile is looked up when a new report
names the pilot, at most once in 30 days, and when somebody verifies the pilot. The site keeps its
own small copy of each picture and emblem in a public R2 bucket, `img.sc-killboard.com`
([`app/Services/Pictures/`](../app/Services/Pictures/)), and pages show only those copies. What
the site asks of RSI in the background keeps one pace for all machines together: 10 requests a
minute ([`Pace`](../app/Services/Rsi/Pace.php)). README.md, "Pilot pictures", says how this
behaves when somebody verifies a pilot, and when RSI refuses or is away.

**Places.** Places come from the Star Citizen Wiki's API (`places:sync`, every night), with the
corrections in [`config/places.php`](../config/places.php). A name the game showed to players is
used for a place only when two accounts reported it
([`PlaceNames`](../app/Services/Places/PlaceNames.php)).

## Background work

The queue worker runs the jobs in [`app/Jobs/`](../app/Jobs/) from two queues, `default` and
`profiles`. The scheduler runs what [`routes/console.php`](../routes/console.php) lists:

| What | How often |
| --- | --- |
| Copy of the database to the private R2 bucket (`database:backup`) | Every 15 minutes, when set up |
| New ships and their pictures (`ships:sync`) | Daily at 05:30; every 15 minutes while no ship has details yet |
| Places (`places:sync`) | Daily at 05:15; every 15 minutes while there are none |
| Corrected place names on stored kills | Every 15 minutes, when there are new corrections |
| The game's server status from RSI's status page | Every 5 minutes |
| The newest app release from GitHub, and a copy of its installer when there is none yet | Every 10 minutes |
| Pilot pictures that wait for a copy (`pictures:catch-up`) | Every minute, while there are any |
| Expired links, cache entries, failed jobs older than 14 days, ended sessions, expired page data | Daily, hourly or every 5 minutes |

Pages and the app's API never wait for GitHub, the wikis or RSI's status page: jobs ask them,
and requests read the last answer. Two requests do ask another site while the person waits:
signing in asks Discord, and verifying a pilot asks RSI for that pilot's profile.

## Where data is kept

- **Postgres**: pilots, ships, places, kills and reports, accounts, connected apps, sessions, the
  queue, the shared cache (rate limits, locks, the newest release) and the ship pictures.
- **The machine's disk**: the data of the pages, cached for a short time
  (`KILLBOARD_CACHE_STORE`, [`config/killboard.php`](../config/killboard.php)), and ship pictures
  already served once.
- **Cloudflare R2**: copies of the database in a private bucket, and pilot pictures and the app's
  installers in a public one (README, "Backups", "Pilot pictures" and "Installers for the
  Microsoft Store").
- **On the player's PC**: `settings.json` and `queue.json` in `%APPDATA%\SC Killboard`; the app's
  log, the window's browser data and downloaded updates in `%LOCALAPPDATA%\SC Killboard`; the
  token and the PC's key in Windows' Credential Manager.

## Nine languages

The site speaks English, German, Spanish, French, Korean, Russian, Ukrainian and Chinese in
simplified and traditional characters. Every text is in `lang/<language>/site.php`, for `en`,
`de`, `es`, `fr`, `ko`, `ru`, `uk`, `zh-CN` and `zh-TW` ([`lang/`](../lang/)), and
[`config/killboard.php`](../config/killboard.php) lists them under `locales`.
[`SetLocale`](../app/Http/Middleware/SetLocale.php) uses the language the visitor chose, kept in
a cookie for a year, else the best match for the browser's languages, else English.
[`HandleInertiaRequests`](../app/Http/Middleware/HandleInertiaRequests.php) hands a page the
texts of its language. [`tests/Feature/LanguageFilesTest.php`](../tests/Feature/LanguageFilesTest.php)
fails when a text is missing in one language or has lost a placeholder.

The Windows app speaks the same languages: that of Windows, or the one chosen in its settings.
Its texts, the installer's too, are in one file per language,
[`windows-app/frontend/src/texts/`](../windows-app/frontend/src/texts/), where a language
leaves out what is the same as in English. The app tells the site its language
(`Accept-Language`), so that the site's own words in the window come in it too.
[`text_test.go`](../windows-app/frontend/text_test.go) fails when the app and the site differ
in their languages, when a text is missing, or when a text names a button by another name.

## Where each part lives

| Path | What is there |
| --- | --- |
| [`routes/`](../routes/) | `web.php` (pages), `app-api.php` (the app's API), `stateless.php` (small public answers), `console.php` (the schedule) |
| [`bootstrap/app.php`](../bootstrap/app.php) | Middleware order, the forgery check, error pages |
| [`app/Http/Controllers/`](../app/Http/Controllers/) | Pages; `Api/` holds the app's API |
| [`app/Http/Requests/`](../app/Http/Requests/) | The rules every request body is checked against |
| [`app/Http/Middleware/`](../app/Http/Middleware/) | Security headers, the PC's signature, the visitor's address, sessions only when needed, language |
| [`app/Providers/RateLimitServiceProvider.php`](../app/Providers/RateLimitServiceProvider.php) | Every rate limit |
| [`app/Services/Kills/`](../app/Services/Kills/) | Reports to kills: ingestor, merger, standings, pilots, moderation, suspicious accounts |
| [`app/Services/Board.php`](../app/Services/Board.php) | Everything the public pages read |
| [`app/Services/Ships/`](../app/Services/Ships/), [`Places/`](../app/Services/Places/), [`Rsi/`](../app/Services/Rsi/), [`Pictures/`](../app/Services/Pictures/), [`Backups/`](../app/Services/Backups/) | Data from other sites, pictures and backups |
| [`app/Console/Commands/`](../app/Console/Commands/) | Commands for the owner: list the accounts with the most suspicious kills, remove false reports, ban an account and take that back, release or remove a pilot, back up and restore |
| [`config/killboard.php`](../config/killboard.php) | The killboard's own settings and limits; nothing secret |
| [`database/`](../database/) | Migrations, factories, seeders and `data/ships.json` |
| [`lang/`](../lang/) | The site's texts in nine languages |
| [`resources/js/`](../resources/js/) | The Vue pages, components and layout |
| [`resources/views/app.blade.php`](../resources/views/app.blade.php) | The one HTML page around them |
| [`Dockerfile`](../Dockerfile), [`docker/`](../docker/), [`fly.toml`](../fly.toml) | The production image, its processes and the Fly.io machine |
| [`scripts/smoke.sh`](../scripts/smoke.sh) | Checks a running site from the outside, reading only |
| [`tests/`](../tests/) | Pest tests of the site |
| [`windows-app/cmd/sc-killboard/`](../windows-app/cmd/sc-killboard/) | The tray app and its window |
| [`windows-app/cmd/killboard-cli/`](../windows-app/cmd/killboard-cli/), [`cmd/fakegame/`](../windows-app/cmd/fakegame/) | The app without a window, and a fake game that writes a log and serves telemetry, for development |
| [`windows-app/internal/`](../windows-app/internal/) | `engine` (the app without a window), `game`, `gamelog`, `telemetry`, `tracker`, `queue`, `api`, `secret`, `settings`, `files`, `update` |
| [`windows-app/frontend/`](../windows-app/frontend/) | The window's page |
| [`windows-app/build/`](../windows-app/build/) | The installer and how it is built |
| [`.github/workflows/`](../.github/workflows/) | Checks, deploy, the app's release, CodeQL, Scorecard and the daily check of the backups |
