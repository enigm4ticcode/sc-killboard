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
pilots. A webhook is an address of Discord's: whoever knows it can post in one channel, and can
read nothing there.

## The parts

| Part | Where | What it does |
| --- | --- | --- |
| Website | [`routes/web.php`](../routes/web.php), [`app/Http/Controllers/`](../app/Http/Controllers/), [`resources/js/`](../resources/js/) | The feed, pilots, organizations, ships, places, rankings, search, the account page, the page that connects an app, the page that explains how kills count and the feedback page. Laravel 13 with Vue 3 pages through Inertia 3. Pages are rendered on the server first, by a small Node process. Sign-in is with Discord. |
| Admin pages | [`routes/web.php`](../routes/web.php), [`app/Http/Controllers/Admin/`](../app/Http/Controllers/Admin/), [`resources/js/pages/admin/`](../resources/js/pages/admin/) | Under `/admin`, for the people who run the site: accounts and kills, bans, feedback, the log and the site's own channels in Discord. For everybody else who is signed in they do not exist. |
| The app's API | [`routes/app-api.php`](../routes/app-api.php), [`app/Http/Controllers/Api/`](../app/Http/Controllers/Api/) | Eight routes under `/api/app/v1`, private to the Windows app: connect a PC, fetch its token, ask for the newest app, read or end the session, say that the terms of use are agreed to, delete the account of a child, and send kills. There is no public API. |
| Small public answers | [`routes/stateless.php`](../routes/stateless.php) | `/live` (which version of the board's first page is the newest), ship pictures, the sitemaps and the health checks. No session and no cookies. |
| Windows app | [`windows-app/`](../windows-app/) | Written in Go. Reads the game's `Game.log`. Sends each finished kill to the site. The window is a small Vue page drawn by WebView2 (Wails 3). |
| Background work | [`routes/console.php`](../routes/console.php), [`app/Jobs/`](../app/Jobs/), [`app/Console/Commands/`](../app/Console/Commands/) | A queue worker and a scheduler: ships, places, pilots' profiles and pictures, the newest app release, the game's server status, what goes to Discord, backups and clean-up. |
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
   (telemetry: off) --------+                     app API <--.
                            v                     checks: token, PC signature,
 SC Killboard app                                 rate limits, version, every field
   tracker -> queue.json -- HTTPS, token and     |
                            Ed25519 signature ---'
                                                  KillIngestor -> KillMerger -> Standings
   updates <-- GitHub releases of this            -> Board (page caches)
               repository, SHA-256 checked
                                                queue worker and scheduler
                                                server-side rendering (Node, 127.0.0.1)
                                                    |     `--> Discord: kills, feedback, log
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
   ([`internal/gamelog/tailer.go`](../windows-app/internal/gamelog/tailer.go)). The game can
   start a new `Game.log` for each session and move the finished one into `logbackups` (5.0 goes on in
   the same one from the menu into the universe), but it names the pilot and the channel only when it
   starts. An app that starts later therefore reads first the
   finished logs since the game's start, oldest first, and then `Game.log` from its beginning. It
   looks through 60 of them at most, and leaves them all alone when it cannot tell where this run
   of the game began: another run may have had another pilot. For the same reason it waits, for ten
   minutes at most, while a running game is still starting and has not named the pilot yet. The
   parser
   ([`internal/gamelog/parser.go`](../windows-app/internal/gamelog/parser.go)) keeps the few
   lines the board needs: who plays, the game's version and channel, the game mode, destroyed
   vehicles, lines about the place, and leaving the pilot seat. Every other line is dropped
   unread.
3. **It leaves the game's telemetry alone.** Its use is switched off in every app until Cloud
   Imperium Games has made clear whether facts from telemetry may be sent to a site
   (`KILLBOARD_LOG_ONLY`; README, "Game.log only"). An app that has not heard from the site yet
   leaves it off too. The code is still there, and this is what it does when it is switched on:
   the app connects to the game at `127.0.0.1:2942`, on this PC only, and reads one frame every
   half second at most
   ([`internal/telemetry/client.go`](../windows-app/internal/telemetry/client.go)). Telemetry
   adds the ship the pilot flew and a more exact place. Kills always come from `Game.log`. When
   the telemetry does not answer for two minutes in a game that has loaded, the app stops
   asking: until the game ends when it is not switched on, and until the person asks again when
   it is. A game that refuses the passphrase does answer, and the app says that a restart of the
   game helps. When `user.cfg` and the game's options hold different ones, the app tries both,
   each once. The person can still choose to use `Game.log` alone.
4. **The tracker makes reports.** [`internal/tracker/tracker.go`](../windows-app/internal/tracker/tracker.go)
   joins the log and the telemetry by time. A destroyed ship becomes a report when it was
   destroyed for good, was not removed by the game itself, belonged to a player, was credited to
   a player other than its owner, and blew up in the persistent universe, not in Arena Commander
   or the menu. A report waits a moment for the lines that name the place and that say whether
   the pilot had let go of the ship's controls. The tracker always keeps the star system the pilot is
   in, and forgets a station as soon as the log shows that they are far away from it: a kill then
   names the system alone, and never the wrong station. When the game credits a ship to the pilot at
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
   looks first whether a ban is in the way ("Bans", below); then nothing is stored. It applies
   every rule of the board again: nothing the app says is taken on trust. The pilot in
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
    duplicate or ignored, and gets the kill's address, or that it is held ("Kills that appear
    later", below). [`Board`](../app/Services/Board.php)
    refreshes the cached data of the pages that changed. Open pages ask `/live` every 30 seconds
    for the version of the board's first page and reload their list only when it changed
    ([`useLive.ts`](../resources/js/composables/useLive.ts)). The feeds list every kill on the
    board, those of test servers with a label. When the player has chosen channels in Discord,
    their own new kills go there too ("What goes to Discord", below).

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
   the PC, allowed only to report kills, end itself and delete the account it belongs to, with the public half of the PC's key stored beside it.
5. The app keeps the token and the secret half of the key together in Windows' Credential
   Manager, under the site's host name ([`internal/secret/`](../windows-app/internal/secret/)).
   From then on every request carries the token and is signed with the key.

The account page lists the connected PCs, with when each was connected and last used, and can
disconnect each one. The app's own "Disconnect" deletes what it keeps and asks the site to
delete the token (`DELETE /api/app/v1/session`).

## Who has agreed to the terms of use

Nobody uses an account or the app before they have agreed to the terms of use and to their kills being
shared. Reading the board needs neither. The terms have a date (`terms_version` in
[`config/killboard.php`](../config/killboard.php)), and an account has the date of the ones it agreed to
([`Terms`](../app/Services/Terms.php)).

- **On the site.** Somebody new comes back from Discord to the page `/agree`. What Discord said about
  them waits in their session for 15 minutes, and the account is made when they press "I agree"
  ([`SignIn`](../app/Services/SignIn.php), [`AgreementController`](../app/Http/Controllers/AgreementController.php)).
  Somebody signed in whose account has not agreed, or only to earlier terms, is taken there from every page
  ([`AsksForAgreement`](../app/Http/Middleware/AsksForAgreement.php)). Who says no is signed out.
- **In the app.** The installer installs only once a box is ticked, and tells the app. After a silent
  installation, which is how the Microsoft Store and the app's own updates install it, the app asks when it
  opens. Before the answer it reads no log and asks the site nothing; "I don't agree" and closing the window
  end it ([`internal/engine/terms.go`](../windows-app/internal/engine/terms.go)).
- **Children.** California's Digital Age Assurance Act (Civil Code 1798.500 to 1798.504) makes an app in an app store
  ask Windows for the person's age group from January 1, 2027 on. Before anything else the app asks
  ([`internal/age`](../windows-app/internal/age/age.go)), in the United States only: Windows does not tell the state,
  and the law forbids to ask where it is not required. A child under 13 is told that the app is not for them. It reads
  no log and sends no kills, and if the PC is connected it has the account deleted (`DELETE /api/app/v1/account`), as
  the button on the account page does: the kills stay. The site does not write down why. For somebody from 13 to 17
  the question says that a parent or guardian has to answer it, also when the box in the installer was ticked or they
  agreed before; the app remembers only that a parent has. No text may suggest to change the age in Windows: the law
  forbids that too. Version 0.8.0 is the first that asks. It had to be out before January 1, 2027, and to be a forced
  one, because older ones would have to ask before July 1, 2027.
- **Between the two.** The session names the terms that apply and whether the account has agreed. If it has
  not and the person has agreed in the app, the app says so (`POST /api/app/v1/terms`). Kills from an account
  that has not agreed get `403` with `terms_required`, and wait in the app.
- **The proof.** Each answer is a row in `terms_agreements`: the account, the date of the terms, when, on the
  site or in which version of the app, and in which language it was asked. After the account is deleted it stays
  for three years, with a code made from the Discord account number instead of the account.

To change the terms, edit `lang/*/terms.php`. For a change that matters to people, also move the date there and in
`terms_version`, and say in `agree.changed` (`lang/*/site.php`) what is new: then everybody is asked again, on the site
at the next page and in the app within the hour. The app's own date (`TermsVersion`) follows with its next release, and
may be older than the site's but never newer.

## Bans

A ban is for somebody who makes kills up or misuses the site. It is on an account and on its
pilots ([`Bans`](../app/Services/Kills/Bans.php),
[`Moderation`](../app/Services/Kills/Moderation.php)), and lasts from one day to a year, or for
good ([`BanLength`](../app/Enums/BanLength.php)). An admin sets it on the page of the account, or
a command does (`accounts:ban`).

The table `bans` keeps what a ban holds: a row for the account, and one for each pilot it has when
the ban begins, with the number that the pilot's own app had sent. A pilot that was taken off the
board at the person's wish is held too. Each row has its beginning and its end, or none when the ban
is for good, and a code made from the person's number at Discord, which finds them again when they
delete the account and sign in anew. It stays as it is whoever gets the pilot or the number later. For the pages, the account itself has the ban that lasts now (`banned_at`, `banned_until`).

- **What it stops.** Nothing counts that the account reports, and nothing that another account
  reports as a pilot with the same name and the same number. So a banned person can neither add a
  kill nor confirm one, with a second account either. The person can verify no pilot, choose no
  channel in Discord and send no feedback
  ([`NotWhileBanned`](../app/Http/Middleware/NotWhileBanned.php)).
- **What it hides.** The kills of the banned pilots, whoever reported them: from every list, number,
  leaderboard and search, and their own pages answer "not found". Nothing is written into the kills.
  Every question the pages ask starts from the kills that are on the board
  ([`Kill::notHidden()`](../app/Models/Kill.php)), and that looks at `bans`, so they are back the
  moment the ban ends, however it ends. Pages that are kept follow within minutes; when a ban ends
  by itself, the lists for search engines can take two hours. The ships the pilots lost stay: those
  are the kills of others. What others report about a banned pilot is stored and is there after the
  ban; the app that sent it gets no address for the kill until then. Hidden kills are judged like all
  others, and the admins see them. When somebody else shows that the pilot is theirs, only what the
  banned account itself had reported as this pilot stays hidden (`is_taken_over` in `bans`).
  `pilots:release` shows all of the pilot's kills again.
- **What the pilot's page says.** "Banned", and that the kills are hidden while the ban lasts; not
  until when. A name that nobody has verified can be somebody else's, whom the banned account had
  wronged. The page of such a pilot says that an account that reported as the pilot is banned, and
  leads to the page where the owner can verify the pilot. The label goes when another account has
  verified the pilot. A pilot who was taken off the board has none, and neither has one that nobody
  has verified once the false kills are removed: then nothing is hidden
  ([`Board::pilotFacts()`](../app/Services/Board.php)).
- **When only the name or only the number is the same.** That can be somebody the banned account
  had wronged: anybody can report under a name that nobody has claimed, or with a number they have
  read in their own log. The site answers as for every pilot that belongs to another account
  (`409`), and the app does not say that there is a ban; the pilot's page does. The app keeps the
  kills. Whoever then shows on their RSI profile that the pilot is theirs can go on with it, unless
  the banned account had shown the same. Whoever had the number confirmed before is not asked. It
  can also be the banned person under a new name, so the log says it to the admins
  (`pilot.from_banned`), for as long as the rows in `bans` are there. `pilots:release` takes a pilot out of a ban.
- **What it leaves.** The connected PCs stay connected. The person can sign in, look at everything,
  connect and disconnect PCs, stop the posts in Discord and delete the account. Every page tells them
  of the ban and when it ends ([`BanNotice.vue`](../resources/js/components/BanNotice.vue)). A ban
  takes the admin pages away from an admin.
- **What the app hears.** `POST /api/app/v1/kills` answers `200`. Each kill is "ignored", with a
  message that names the ban, so that the app does not send it again. Beside `results` stands
  `ban`: `until`, the end or null when there is none; `pilot`, the pilot's name when the ban is on
  another account that has this pilot, else null; and `url`, the page that says more.
  `GET /api/app/v1/session` has a `ban` with `until` and `url`, or null, so that the app knows it
  before the next kill. The app shows it as the problem `banned` or `pilot_banned` until the ban
  is over, and with one notification
  ([`internal/engine/engine.go`](../windows-app/internal/engine/engine.go)). Older versions
  of the app show only the message beside each kill.
- **How it ends.** By itself, or when somebody takes it back (`accounts:unban`). A new length for
  somebody who is banned counts from that moment. What happened during the ban does not count
  afterwards either, when the app sends it only then: the rows in `bans` stay until no kill from
  that time can be reported any more. A ban that was taken back covers nothing. If another account's
  verified pilot has reported with the banned pilot's number in the meantime, the number stays with
  that pilot until an admin releases it (`pilots:release`); the log has it.
- **When the person deletes the account.** The number at Discord, the pilots with their game
  numbers, and the link from the reports to the account stay until the ban is over, or it would
  end with a new sign-in. The name, the picture, the PCs and everything else go at once, and the
  rest within a day after the ban is over
  ([`AccountRemoval`](../app/Services/AccountRemoval.php)). A ban for good keeps it for good.
  Whoever signs in again before that, and agrees to the terms of use, has the old account back, with the ban.

## Kills that appear later

Somebody who streams the game can be found through the board while they play. A full admin can
protect such a player on the page of the account: for a time
([`BanLength`](../app/Enums/BanLength.php) without "for good"), and with a delay
([`HoldDelay`](../app/Enums/HoldDelay.php)). The table `protections` has one row for each protected
account.

- **What is held.** Every kill whose killer or victim is a pilot of the account, whoever reports it,
  while it is younger than the delay. The time of the kill counts, so a kill from just before the
  protection began is held too. It appears when its delay or the protection is over, whichever comes
  first, with the time it happened. When both pilots are protected, the later of the two counts.
- **How.** As with bans, nothing is written into a kill, and every question the pages ask leaves the
  held ones out ([`Kill::notHeld()`](../app/Models/Kill.php)). Who is protected is read once in a
  request ([`ProtectedPilots`](../app/Services/Kills/ProtectedPilots.php)). A held kill is on no page and in no
  number, and its address answers "not found". It is stored, merged, confirmed and judged like all
  others. While its pilot is banned, a kill stays hidden also when nothing holds it any more.
- **What has to happen besides.** `held_kills` lists the kills that are held. Each minute, while
  there is something to do, a job ([`Protections`](../app/Services/Kills/Protections.php)) notes the
  new ones and takes them off the pages that are kept. When a hold is over, it refreshes these pages
  and posts the kill to the channels in Discord that would have had it at once.
- **What the app hears.** The status `held`, without an address and without a reason, whichever
  pilot's app asks. The app shows nothing of the kill and asks again, until the answer is `duplicate`
  with the address. Versions before 0.9.0 show such a kill as waiting to be sent.
- **Who knows.** The full admins, and the player on their own account page. The words for it come from
  the server (`lang/*/admin.php`) and not with the texts that every visitor's browser loads.
- **What it cannot do.** The site knows a pilot, and the number the game uses for them, only once
  their app has reported a first kill or loss. Until then their losses are not held, and the page of
  the account says so. The log of the game itself names the pilots to everybody who was near.

## What goes to Discord

The site posts in Discord through webhooks; it has no bot
([`app/Services/Discord/`](../app/Services/Discord/)). Each message is in the language of the page
on which the channel was chosen.

- **A player's kills.** On the account page a player chooses one of their servers and a channel in
  it, on a page of Discord's own (OAuth, with the scope `webhook.incoming`). Discord sends people
  back only to addresses it was told of, so the answer comes to the address of the sign-in,
  `/sign-in/discord/callback`. A random state in the session tells the two apart
  ([`ChannelPicker`](../app/Services/Discord/ChannelPicker.php)). Discord makes a webhook for the
  channel, the site posts a first message and keeps the webhook. An account can have ten channels
  in any servers, as many as a pilot can have organizations at RSI; Discord does not say what a
  channel is called, so the player can name each. From then on every new kill that the player's own
  app reports is posted there as a small card: who destroyed whose ship, where and when, a picture
  of the ship, and links to the kill, the ships and the place, and to both pilots and their
  organizations here and at RSI
  ([`KillMessage`](../app/Services/Discord/KillMessage.php)). A kill that only others credit to the
  pilot is not, and neither is one that is over an hour old.
- **Invitations to a channel.** Discord lets only those choose a channel who may manage webhooks in
  that server, which most members of an organization may not. So a player who chose one can send
  others a link, `/join/` and a random code
  ([`Invitations`](../app/Services/Discord/Invitations.php)). Whoever follows it and agrees has
  their own kills posted there too (`discord_channel_guests`), and can leave at any time. The player
  who invited them sees their names and those of their pilots, can remove each, which also makes a
  new link, and can make a new link that ends the old one. The kills go through that player's
  webhook: when they stop the channel or delete their account, it ends for everybody, and the
  account page of each guest says so and who ran it (`ended_channels`). So that it need not end,
  they can offer the channel to one of the guests
  ([`Handover`](../app/Services/Discord/Handover.php)). Whoever agrees runs it from then on, with
  the same webhook, name, link and guests, and the player before them stays as a guest. Nobody is
  added by their organization, because the board knows only a pilot's main one, and because
  everybody decides for themselves.
- **Many kills in one channel.** Discord takes only so many messages a minute from a webhook, and
  says when it has had enough. Then the site asks nothing more of that webhook for as long, and the
  messages that come for it stand in a line, one every two seconds
  ([`DiscordApi`](../app/Services/Discord/DiscordApi.php)). Those for other channels go out in the
  meantime, although one process works on the queue.
- **Feedback.** Anybody can open `/feedback`, and whoever is signed in can send a problem or an
  idea. It is stored first. Then it becomes a thread of its own in the owner's forum, with the
  person's name and number at Discord, their account, their pilots, the page they came from, their
  browser and the version of their app
  ([`FeedbackMessage`](../app/Services/Discord/FeedbackMessage.php)). When Discord does not take
  the text, because of a link in it for example, the thread is opened without it and points to the
  admin page.
- **The log**, which the next section describes, goes to a channel of the owner's
  ([`LogMessage`](../app/Services/Discord/LogMessage.php)). Accounts are in it by number, with a
  link to their admin page, those of the admins too.

A full admin sets up the two channels of the site at `/admin/discord` (README, "Admin pages,
feedback and the log"). The admin pages show feedback and the log without them too. Feedback waits
until there is a forum that works and is posted then; a new channel for the log starts with what
happens from then on.

All requests to Discord go through [`DiscordApi`](../app/Services/Discord/DiscordApi.php). While
Discord is away or asks everybody here to slow down, the site asks it nothing. Kills are tried again
for three hours, after which they are no news any more. A webhook that Discord no longer knows is
not used again, and the account page or the admin page says so. Stopping deletes a webhook in
Discord too when Discord made it for the site; one that somebody made by hand is theirs.

## The admin pages and the log

There are two roles ([`AdminRole`](../app/Enums/AdminRole.php)):

| | Full admin | Sub-admin |
| --- | --- | --- |
| Look up accounts and kills | yes | yes |
| Ban an account that is no admin's, change how long, take the ban back | yes | yes |
| Take back what an account reported, or remove kills | yes | no |
| Make and remove sub-admins, on the page of the account | yes | no |
| Read the feedback and the whole log, and choose the site's channels in Discord | yes | no |
| Is made with | the command `accounts:admin` only | a full admin's button |

[`OnlyAdmins`](../app/Http/Middleware/OnlyAdmins.php) guards every page under `/admin`. Whoever is
signed in and has no role, or not the role a page needs, gets "not found". An admin must have come
from Discord in this session, at most 12 hours ago; otherwise the page sends them there first. A
long list of reports or kills takes a while to remove, so a first part goes at once and the rest
follows in the background ([`FinishCleanUp`](../app/Jobs/FinishCleanUp.php)).

The log ([`AuditLog`](../app/Services/Audit/AuditLog.php)) keeps what happened to accounts and what
the people who run the site did: accounts created, deleted, banned and unbanned, admins made, removed
and signed in, PCs connected and disconnected, pilots verified, released and removed, reports and
kills removed, feedback sent, and channels chosen and taken back
([`AuditAction`](../app/Enums/AuditAction.php)). What a command did is in it as well. It holds the
numbers of accounts, pilots and kills and no names; the admin pages look the names of accounts up
when somebody reads it, so a deleted account has none.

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

The queue worker runs the jobs in [`app/Jobs/`](../app/Jobs/) from three queues, in this order:
`default`, `discord` (everything that is posted there) and `profiles`, which can be many. The
scheduler runs what [`routes/console.php`](../routes/console.php) lists:

| What | How often |
| --- | --- |
| Copy of the database to the private R2 bucket (`database:backup`) | Every 15 minutes, when set up |
| New ships and their pictures (`ships:sync`) | Daily at 05:30; every 15 minutes while no ship has details yet |
| Places (`places:sync`) | Daily at 05:15; every 15 minutes while there are none |
| Corrected place names on stored kills | Every 15 minutes, when there are new corrections |
| The game's server status from RSI's status page | Every 5 minutes |
| The newest app release from GitHub, and a copy of its installer when there is none yet | Every 10 minutes |
| Pilot pictures that wait for a copy (`pictures:catch-up`) | Every minute, while there are any |
| Feedback and the log for the owner's channels in Discord | Every minute, while something waits and there is a channel for it |
| Entries of the log older than a year | Daily at 04:05 |
| Notices of ended channels that nobody has read for a year, and who agreed to the terms of accounts deleted three years ago | Daily at 04:10 |
| Bans that are over, and what was kept for them of deleted accounts | Daily at 04:15 |
| Expired links, cache entries, failed jobs older than 14 days, ended sessions, expired page data | Daily, hourly or every 5 minutes |

Pages and the app's API never wait for GitHub, the wikis or RSI's status page: jobs ask them,
and requests read the last answer. A few requests do ask another site while the person waits:
signing in and choosing a channel ask Discord, so does an admin who saves or tests a channel of the
site, and verifying a pilot asks RSI for that pilot's profile.

## Where data is kept

- **Postgres**: pilots, ships, places, kills and reports, accounts, connected apps, sessions, the
  queue, the shared cache (rate limits, locks, the newest release) and the ship pictures. The
  webhooks of chosen channels (`discord_channels`, their secret half encrypted) stay until somebody
  stops the posts or deletes the account, who joined them (`discord_channel_guests`) until they
  leave, are removed or delete the account, the notice of a channel that ended (`ended_channels`)
  until they have read it, for a year at most, feedback (`feedback`) until the person deletes the
  account, the log (`audit_entries`) for a year, and who agreed to the terms of use
  (`terms_agreements`) until three years after the account is deleted.
- **The machine's disk**: the data of the pages, cached for a short time
  (`KILLBOARD_CACHE_STORE`, [`config/killboard.php`](../config/killboard.php)), and ship pictures
  already served once.
- **Cloudflare R2**: copies of the database in a private bucket, and pilot pictures and the app's
  installers in a public one (README, "Backups", "Pilot pictures" and "Installers for the
  Microsoft Store").
- **Discord**: what was posted there. It stays when the posts are stopped and when an account is
  deleted; whoever runs the channel can delete it.
- **On the player's PC**: `settings.json` and `queue.json` in `%APPDATA%\SC Killboard`; the app's
  log, the window's browser data and downloaded updates in `%LOCALAPPDATA%\SC Killboard`; the
  token and the PC's key in Windows' Credential Manager.

## Nine languages

The site speaks English, German, Spanish, French, Korean, Russian, Ukrainian and Chinese in
simplified and traditional characters. Every text is in `lang/<language>/site.php`, for `en`,
`de`, `es`, `fr`, `ko`, `ru`, `uk`, `zh-CN` and `zh-TW` ([`lang/`](../lang/)), and
[`config/killboard.php`](../config/killboard.php) lists them under `locales`. The texts of the admin
pages, and of what the site posts in the owner's own channels, are beside it in `admin.php`; only the
admin pages hand them to a browser ([`AdminText`](../app/Support/AdminText.php)). The terms of use
are long, so they are in `terms.php` and only their own page gets them
([`TermsController`](../app/Http/Controllers/TermsController.php)). Their English text counts, and
what they promise about the app and the data has to stay true.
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
| [`app/Http/Controllers/`](../app/Http/Controllers/) | Pages; `Api/` holds the app's API, `Admin/` the admin pages |
| [`app/Http/Requests/`](../app/Http/Requests/) | The rules every request body is checked against |
| [`app/Http/Middleware/`](../app/Http/Middleware/) | Security headers, the PC's signature, the visitor's address, sessions only when needed, language, who may open the admin pages, what somebody who is banned cannot do |
| [`app/Providers/RateLimitServiceProvider.php`](../app/Providers/RateLimitServiceProvider.php) | Every rate limit |
| [`app/Services/Kills/`](../app/Services/Kills/) | Reports to kills: ingestor, merger, standings, pilots, bans, moderation, suspicious accounts |
| [`app/Services/Discord/`](../app/Services/Discord/) | Channels in Discord: choosing one, its webhook, and the messages with kills, feedback and the log |
| [`app/Services/Audit/`](../app/Services/Audit/), [`AccountRemoval.php`](../app/Services/AccountRemoval.php) | The log and its words, and deleting an account |
| [`app/Services/Board.php`](../app/Services/Board.php) | Everything the public pages read |
| [`app/Services/Ships/`](../app/Services/Ships/), [`Places/`](../app/Services/Places/), [`Rsi/`](../app/Services/Rsi/), [`Pictures/`](../app/Services/Pictures/), [`Backups/`](../app/Services/Backups/) | Data from other sites, pictures and backups |
| [`app/Console/Commands/`](../app/Console/Commands/) | Commands for the owner: list the accounts with the most suspicious kills, remove false reports, ban an account and take that back, make an admin, release or remove a pilot, back up and restore |
| [`config/killboard.php`](../config/killboard.php) | The killboard's own settings and limits; nothing secret |
| [`database/`](../database/) | Migrations, factories, seeders and `data/ships.json` |
| [`lang/`](../lang/) | The site's texts in nine languages, `admin.php` those of the admin pages, `terms.php` the terms of use |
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
