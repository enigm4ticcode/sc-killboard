# Security: what SC Killboard promises, and why it holds

This page has two parts.

- [What you can expect](#what-you-can-expect) and [what you cannot expect](#what-you-cannot-expect)
  are for everybody who uses the site or the Windows app.
- [Why the promises hold](#why-the-promises-hold) is for you if you check or change the code:
  what is protected, who might attack and how, where trust changes, and how the design and the
  code answer each risk.

To report a security problem, follow [SECURITY.md](../SECURITY.md). Never put it into an issue.

A few words first. The site is sc-killboard.com. The app is the Windows tray app in
[`windows-app/`](../windows-app/). The token is what the site gives an app when its owner
connects it; the PC's key is a key pair the app makes on the PC at the same time. A report is
what one app sends about one destroyed ship; a kill is what the site makes of all the reports
about that ship. [architecture.md](architecture.md) says how the parts fit together.

## What you can expect

The site and the app keep these promises. Each one is built into the code, and a way to break
one is a security problem: [SECURITY.md](../SECURITY.md#what-counts) says how to report it.

1. **Only finished kills leave your PC.** The app never sends `Game.log`, a line of it, a file
   path or anything else from your PC. For each kill it sends the killer's name and game number,
   the game number of the destroyed ship's owner, the destroyed ship's class and its number in
   the game, the ship you flew, the place, the time, the reason the game gave, whether you had
   just been at the controls of the destroyed ship, and a key made from the kill. With the kills go your pilot's name and number, the server, the game's
   version, the app's version and the time on your PC's clock. Each request names the app's
   version and the system it runs on. To connect, the app sends your PC's name, its version and
   the public half of the PC's key.
   [`KillReportRequest`](../app/Http/Requests/KillReportRequest.php) lists every field the site
   takes.
2. **The app connects only where this list says.**
   - The site built into it, `https://sc-killboard.com`, over HTTPS.
   - The game on this PC, at `127.0.0.1:2942`, only if its telemetry is used. The site has
     switched that off in every app until Cloud Imperium Games has made clear whether facts from
     it may be sent. The terms of use name `Game.log` as the only source.
   - When you press Update: this repository's releases on GitHub, and the addresses GitHub
     sends the download on to, over HTTPS only.

   A page it shows you, such as a kill or the terms of use, opens in your own browser. It is one
   of the site's own pages, or the site named its `https://` address. On a PC without WebView2, the installer starts Microsoft's WebView2
   installer, which comes with it and downloads WebView2.
3. **The telemetry passphrase stays on your PC.** While the telemetry is off (rule 2), the app
   does not use it. Otherwise it reads it from the game's own options,
   or from the game's `user.cfg` when you have written it there, each time it connects to the
   game. It keeps it in memory only, sends it to the game at `127.0.0.1` and nowhere else, and
   writes it into no file and log of its own.
4. **The app changes one setting of the game, and only when you ask.** It writes into the
   game's `user.cfg` only when you press the button that switches telemetry on, and then only
   that one setting. The rest of the file stays as it is, and the file as it was before is kept
   beside it as `user.cfg.before-sc-killboard`. The app never opens the game's process: to see
   whether the game runs, it looks at the names of the running programs. It never uses the
   game's calls that press buttons in the cockpit.
5. **Your token is worth nothing without your PC.** The app keeps the token in Windows'
   Credential Manager and sends it to no other site than the one it came from. Every request is
   signed with the PC's key, whose secret half never leaves the PC, and the site refuses a
   request that the PC did not sign. The site keeps only a hash of the token. The one exception
   is a PC connected by a version of the app from before requests were signed: it has no key
   until it is connected again.
6. **Nobody connects a PC to your account but you.** A PC is connected only after you, signed
   in, approve its code on the site. The page shows the code, which the app shows too, and the
   PC's name. A code lasts 15 minutes, only one account can approve it, and the token is handed
   out once.
7. **The app installs only this project's releases.** It downloads an update only from this
   repository's releases on GitHub, and keeps it only when its SHA-256 is the one GitHub
   computed for the published installer, which the site passes on. It installs it for you alone, without administrator
   rights. The address is built into the app, so not even the site can make it install another
   program.
8. **The board says what is confirmed and what is not.** Every field of every report is checked
   against what is allowed, and the rules of the board are applied again on the site. A kill is
   confirmed only when the killer's app and the victim's app have both sent it, from two
   accounts. Kills that one side alone reported are shown and counted as unconfirmed, and have a
   leaderboard of their own. Automatic limits against made-up kills mark a kill as suspicious,
   and such a kill is on no leaderboard. While an account is banned, nothing counts that it
   reports, or that any account reports as one of its pilots, and the kills of these pilots are
   hidden.
9. **Pages run only the site's own scripts.** The Content Security Policy lets a page load
   scripts, styles, fonts and data only from the site itself, and pictures only from the site,
   its own picture bucket, Discord's picture server and the page itself (`data:`). No other
   site can show a page of SC Killboard in a frame. Your browser asks RSI for
   nothing until you follow a link there.
10. **Signing in shares little, and reading shares nothing.** Sign-in asks Discord for your
    public profile only: no email address, no servers. The site keeps your Discord account
    number, name and picture, and neither a password nor access to your Discord account. Reading
    the board needs no account and sets no cookie. What you send on the feedback page goes to the
    owner of the site, here and in a forum of theirs in Discord, with your name and number at
    Discord, your pilots, the page you came from, your browser and the version of your app.
11. **You can undo what you started.** You can disconnect each PC on the account page or in
    the app. You can delete your account: its tokens, sessions, open codes, feedback and channels
    in Discord go at once, your pilots are released, and the kills you reported keep only a random
    number, so that false ones can still be removed together. That you agreed to the terms of use stays
    on record for three years, under a code made from your Discord account number. While you are banned, your Discord
    account number and your pilots stay until the ban is over, or a new sign-in would end it.
12. **Your kills go to Discord only where you chose.** The site posts them only in a channel that
    you chose yourself, signed in, on a page of Discord's own, or in one of another player who
    invited you, after you agreed on the site. Discord tells the site the numbers of that server
    and channel and gives it a webhook, an address with which it can post in that
    one channel and read nothing there. The site keeps the secret half of it encrypted and shows it
    to nobody, the players you invite included. Only kills that your own app reported are posted,
    and those of players you invited, so nobody else can fill your channel. You see who they are
    and can remove each of them; whoever has your link sees your name at Discord, and you see the
    names of those who agreed and of their pilots. You can hand the channel over to one of them, who
    has to agree; the webhook stays with the site. When you stop it, the site forgets the webhook
    and has Discord delete it.
13. **Nothing happens before you agree.** The site makes no account, and the app reads no log and sends
    nothing, before you have agreed to the [terms of use](https://sc-killboard.com/terms) and to your kills
    being shared. The site takes no kill from an account that has not. When the terms change in a way that
    matters, you are asked again.
14. **Your age group stays on your PC.** California's law makes the app ask Windows for it from January
    1, 2027 on. It asks only when the region set in Windows is the United States, once at each start,
    and gets a group such as 13 to 15, never an age or a date of birth. For somebody under 18 it asks a
    parent or guardian to agree, also when they have agreed themselves before. For a child under 13 it
    reads no log and sends no kills. If the PC of a child is connected, it has the account deleted: that
    request is all the site hears of it, and it writes down only that the account was deleted. The
    answer itself is not saved, not logged and not sent; the app only remembers on your PC that a parent
    has agreed. Everybody else sees no difference, and neither does anybody whose Windows gives no
    answer.

## What you cannot expect

- **Proof that a kill happened.** The signature shows which PC sent a report, not that the kill
  happened: whoever owns the PC owns its key. One account can report a kill that never happened,
  and it stands on the board as unconfirmed. Two accounts that work together can make a false kill
  look confirmed. Automatic limits against made-up kills exist, but they cannot catch everything.
  To report a false kill, write to the address on the site's [legal page](https://sc-killboard.com/legal).
  The owner of the site can take back everything one account reported, and ban the account with
  its pilots.
- **A ban on a person.** A ban holds an account and its pilots. Somebody who comes back with another
  Discord account and another pilot is a new person to the site. So is somebody who renames their
  pilot and verifies the new name with another account; the admins read in the log that the pilot
  has the game number of a banned one.
- **Taking back what is in Discord.** What the site has posted in a channel stays there when you stop
  it or delete your account. Whoever runs that channel can delete it, and decides who reads it.
- **Protection on a PC that is not yours alone.** The app runs as you and keeps its token where
  Windows keeps your credentials. Programs that run under your Windows account can do what you
  can do.
- **No warning from Windows at first.** From the release after 0.3.0 on, the app and its
  installer are signed, but Windows may still warn about a program it has seen on few PCs.
  [SECURITY.md](../SECURITY.md#check-the-installer) says how to check the signature and the
  SHA-256.
- **A key on every connected PC.** A PC connected by a version of the app from before requests
  were signed (0.1.0) has a token without a key, and the site lets its requests through unsigned,
  except for the deletion of the account. Disconnect it and connect it again to give it a key. No
  such PC was left on the site on December 23, 2026, and without a key none can be connected now.
- **Privacy of the board.** What the board shows is public: pilots' names, their kills and
  losses, ships, places and times, and the pictures and organizations of their RSI profiles.
- **A review of the game or of CIG's work.** This project does not review Star Citizen, its
  telemetry service, CIG's SDK or RSI's website, and cannot correct anything in them. A
  weakness there goes to CIG, as [SECURITY.md](../SECURITY.md#a-weakness-in-the-game-goes-to-cig)
  says.
- **An outside review.** Nobody outside the project has reviewed this page or the code.
- **The Mac app.** The app is also built for macOS, for testing. That build is never published as
  a release; it is kept only with each run of the workflow.

## Why the promises hold

This part is the assurance case: the argument that the promises above hold. It says what is
protected, who might attack and how, where trust changes, which rules of secure design the site
and the app follow, how they check what comes in, how they are hardened, how credentials are
kept and replaced, and how they counter the common mistakes in code of this kind. It ends with
the claims, the arguments and the evidence side by side. It was written from the code of `main`
on 19 December 2026. Feedback, channels in Discord, the admin pages and bans with an end were added
on 22 December 2026, and invitations to a channel on 23 December 2026.

### What is protected

- People's accounts and sessions on the site.
- The apps' tokens and the PCs' keys.
- The admin pages, and what can be done there.
- The webhooks of the channels in Discord.
- The board's truth: that kills, pilots and rankings come from real reports, and that nobody
  changes what is not theirs.
- The player's PC: their files, the game's files, the telemetry passphrase, and `Game.log`,
  which never leaves the PC.
- The little personal data the site keeps: Discord account numbers, names and pictures, the
  names of connected PCs, what people write as feedback, with the page they were on and their
  browser, and network addresses in sessions and rate limits.
- The site's secrets and its backups.
- The release files, and the way updates reach installed apps.
- That the site stays up.

### Who might attack, and how

| Threat | For example | What counters it |
| --- | --- | --- |
| A player wants kills they did not make. | Sends made-up kills with their own app, token and key, or by hand. Uses a second account as the "victim". | The site checks every field and applies the board's rules again. A kill is confirmed only when the killer's app and the victim's app have sent it from two accounts; until then every page says that it is not. Automatic limits against made-up kills hold for confirmed and unconfirmed kills alike, and a kill over them is marked as suspicious and is on no leaderboard. They are not described on purpose. The owner sees which accounts are answerable for the most suspicious kills, can ban an account, which hides the kills of its pilots while the ban lasts, and can take back for good everything an account reported, on the admin pages or with commands (`reports:suspicious`, `accounts:ban`, `accounts:unban`, `reports:remove`). |
| A banned person wants to go on. | Signs in with a second account, reports as the same pilot or under the pilot's new name, has a friend's kill confirmed, verifies the pilot for another account, deletes the account and signs in again, or lets the app send everything after the ban. | The ban is on the account and on its pilots, by name and by the game number their own app has sent, and is looked up with every report before anything is stored. When only one of the two is the same, the report is refused until the pilot is verified, and the log tells the admins about it. A pilot the banned account had verified cannot be verified for anybody else. The number at Discord and the pilots outlive the account until the ban is over. What happened during a ban does not count later either. |
| Somebody wants another player banned. | Reports made-up kills under that player's name or with their game number, and is banned with the pilot. | The player shows on their RSI profile that the pilot is theirs, and goes on. Until then the pilot's kills are hidden with the ban; afterwards only those that the banned account itself had reported as this pilot. The pilot's page says "Banned" meanwhile, that an account that reported as the pilot is the reason, and how the owner gets the pilot back. A ban never takes a pilot along that somebody else has verified. When both the name and the number were taken, an admin gives the pilot back (`pilots:release`); the site and the app say whom to write to. |
| Somebody wants the powers of an admin. | Tries the addresses of the admin pages, finds a browser that is still signed in, or takes over an admin's account. A sub-admin wants to do more. | Every request to an admin page checks the role, and answers "not found" without it. It needs a sign-in with Discord in the same session, at most 12 hours old. That stops a copied session cookie in time and a browser that is signed out at Discord. It does not stop somebody at a browser where the admin is still signed in at Discord, which answers without asking: admins lock their computers and use two-factor sign-in there. A full admin is made only with a command on the machine, so a stolen account makes no other. A sub-admin looks up, bans and unbans, and can do nothing that cannot be undone. The pages ban no admin. What an admin does, and each sign-in of one, is in the log, which no page can change. |
| Somebody misuses what the site posts in Discord. | Has another person's kills sent to their own channel, fills somebody's channel through an invitation that was passed on, hides a link in a pilot's name or in feedback, pings a whole server, or finds the address of a webhook. | The choice of a channel belongs to the session and the account that asked, and counts once. An invitation is a random address nobody can guess, and whoever follows it is asked before anything is posted. The player who sent it sees who has joined and with which pilots, which are the names in the messages, and removing somebody also ends the link they came with. Names and texts are written so that Discord shows them as they are, and no message pings anybody. The secret half of a webhook is encrypted in the database and in the queue, and no page and no error message has it. |
| A player wants to take or rewrite another pilot's kills. | Reports under another pilot's name. Claims another pilot's game number. Says that another pilot's kill was blown up from its own controls. | A pilot belongs to the first account that reports as it, and an account may have five pilots that are not verified. Another account is refused and sent to verification, which needs a code in the RSI profile's bio, which only the profile's owner can write. The same goes for a game number that a pilot of another account has. The own app of a killer or victim is believed over others only when that pilot was known before the kill. "At the controls" is believed only from the pilot the other reports credit. |
| Somebody has a token that is not theirs. | Copied from a backup, a screenshot or a request. | The token works only with the PC's signature. The site keeps only a hash. The account page lists every connected PC, with when it was last used, and disconnects it. |
| Somebody approves a code that is not theirs. | Tries codes on the connect page, or gets a person to approve theirs. | A code lasts 15 minutes, has three letters out of 20 and four digits out of 8, and needs a signed-in person. The connect page allows 20 requests a minute per account. The page shows the code and the PC's name, and says to close it when the code differs from the app's. The app shows which account it is connected to. |
| Somebody attacks visitors through the browser. | A pilot name with a script in it, a form on another site, the site in a hidden frame, a link that sends a visitor elsewhere. | Vue escapes every text. The Content Security Policy allows only the site's own scripts. Every form of a signed-in person needs the form token; the session cookie is `SameSite=Lax`. Frames are refused. The site never sends a visitor on to another site that a request names. |
| Somebody floods the site. | Many page loads, searches, sign-ins or reports. | Rate limits, per network address or per account, on the pages that read the database for every visit, search, sign-in, connecting, verifying, choosing channels, feedback, the admin pages and the app's API. Bodies of 1 MB at most. The first page of the board comes from a cache. |
| An outside service answers with something hostile or broken. | A profile picture that claims to be huge, a picture on another host, a release list with odd entries. | Only listed hosts, only over HTTPS. Sizes are limited, a picture's header is read before it is unpacked, and every picture is drawn anew as WebP. Fields are matched against narrow patterns, and the last good answer stays when a new one is wrong. |
| Somebody wants installed apps to run another program. | Takes over the site, or swaps a download on the way. | The app downloads only from this repository's release address, which is built into it, and keeps a file only when its SHA-256 is the one GitHub computed for the published installer. |
| A change or a dependency weakens a rule. | A pull request that lets unsigned requests through, a package with a known vulnerability. | Every change needs a pull request, the approval of a maintainer who did not write it, and the check `laravel-tests`. Tests cover each rule. Lock files, actions pinned to a commit, the base images of the site and of the app's build pinned to a digest, Dependabot, `composer audit`, `npm audit`, `govulncheck`, CodeQL and the OpenSSF Scorecard. |

### Where trust changes

```text
  the game on this PC     (1)  Game.log, options and user.cfg, telemetry at 127.0.0.1
          |                    read only; one setting written when the person asks
          v
  SC Killboard app  -----(2)-- HTTPS, token and PC signature --------->  the site
          ^                                                                ^   ^
          |  (5) releases on GitHub, SHA-256 checked                       |   |
          |                                                                |   |
  browsers  ---------------(3)-- HTTPS, cookies, form token, CSP ----------'   |
  Discord, RSI, GitHub, the Star Citizen Wiki  ---(4)-- answers to jobs -------'
  channels in Discord  <---(4)-- kills, feedback and the log, through webhooks
  maintainers  ---(5)-- pull requests, tags, secrets in Fly.io and GitHub
```

1. **The player's PC and the game.** What the app reads from the game is data: it is matched
   against narrow patterns and never run. It reads `Game.log`, and the finished logs in
   `logbackups` beside it, with the file opened for reading and shared; the game's options file
   and `user.cfg` for two values, whether the telemetry is switched on and its passphrase; the
   RSI Launcher's log for the folders the game is in; and the telemetry at `127.0.0.1` only, which
   the site has switched off in every app. It makes one call to the telemetry,
   the one that streams it. In the game's folder it writes only `user.cfg` and its backup, and only
   when the person asks ([`internal/game/`](../windows-app/internal/game/),
   [`internal/telemetry/client.go`](../windows-app/internal/telemetry/client.go)).
2. **The app and the site.** Neither trusts the other. The app reaches the site only at the
   address built into it, over HTTPS, and signs each request
   ([`internal/api/`](../windows-app/internal/api/)). The site checks the token, the signature,
   the version and every field, and then applies the rules of the board again. In the other
   direction, the app reads an answer of 1 MiB at most, follows no redirect, opens only
   `https://` addresses the site names, waits at most an hour when the site asks it to wait, and
   installs only releases from GitHub. A site that was taken over could stop the apps, make
   them leave the telemetry out, or open other `https://` pages in the person's browser. It
   could not make them install another program: nothing the site answers names a file or a
   program on the PC.
3. **The browser and the site.** Everything from a browser is untrusted. Forms are checked
   against their rules, query text against its limits, and every form of a signed-in person
   needs the form token. The one form without it, the choice of language, needs a header that
   only the site's own pages can send
   ([`PreferencesRequest`](../app/Http/Requests/PreferencesRequest.php)). Every answer carries
   the security headers, error pages too. The app's API takes no cookies at all
   ([`config/sanctum.php`](../config/sanctum.php)).
4. **The site and other services.** Sign-in asks Discord for the public profile only, and
   Socialite checks that the answer belongs to the sign-in this browser started. RSI's profile
   pages and pictures, the Star Citizen Wiki's API, RSI's ship matrix and status page, and
   GitHub's list of releases are asked by jobs, never while a page waits, except a person's own
   verification of a pilot. Their answers are checked field by field, and pictures are fetched
   only from listed hosts. The R2 buckets for backups and pictures each have a token of their
   own. What the site posts in Discord leaves it for good: kills that are public here, in the
   channels their players chose, and feedback and the log in the two channels of the owner. The
   choice of a channel comes back to the address of the sign-in, and a state of its own, kept in the
   session, tells the two apart ([`ChannelPicker`](../app/Services/Discord/ChannelPicker.php)).
5. **Maintainers and releases.** A change reaches `main` only through a pull request that a
   maintainer who did not write it approves and that passes `laravel-tests`
   ([CONTRIBUTING.md](../CONTRIBUTING.md#pull-requests)). A merge deploys the site once CI has
   passed again ([`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml)). A tag
   releases the app: the workflow builds the installer, installs, starts and uninstalls it on
   Windows, and publishes that very file with its checksum; only that one job may change the
   repository's contents ([`.github/workflows/windows-app.yml`](../.github/workflows/windows-app.yml)). The
   site's secrets are in Fly.io's secret store, and the deploy token is a secret of the
   repository.

### Secure design

These are the principles of Saltzer and Schroeder, the usual list for secure design, and how the
site and the app apply each.

| Principle | How it is applied |
| --- | --- |
| Economy of mechanism | One machine, one web application, one app. The app's API has eight routes. The admin pages do what comes up often: look up, ban, and remove false kills. Making a full admin, taking a pilot off the board and going back to a backup take a command on the machine ([`app/Console/Commands/`](../app/Console/Commands/)). Posting in Discord needs no bot, only webhooks. One signing scheme. Every request body, apart from those of the admin pages, is checked in one class of [`app/Http/Requests/`](../app/Http/Requests/), every rate limit is in [`RateLimitServiceProvider`](../app/Providers/RateLimitServiceProvider.php). |
| Fail-safe defaults | Every page that changes data needs a sign-in. Apart from connecting and asking for the newest version, the app's API takes a bearer token and nothing else. A token with a key and no valid signature gets `401`. An app below the minimum version gets `426` and sends nothing more. A kill is unconfirmed until both sides have sent it. An admin page does not exist for whoever has no role. A picture host that is not listed is not asked. The app refuses an address without HTTPS, and a telemetry address that is not on this PC. An update is installed only when its checksum matches. The image build stops when a `.env` file would be in it. The rendering server listens on `127.0.0.1` only. |
| Complete mediation | Every request of the app's API about a session or kills passes the token, its right to report kills, the signature and the rate limit, in that order ([`routes/app-api.php`](../routes/app-api.php)). Every kill is judged again from its stored reports whenever one is added or removed. The connect page checks the code, its time and who may still approve it every time it is opened or sent. Account actions find a token or a channel only among the person's own. Every request to an admin page passes [`OnlyAdmins`](../app/Http/Middleware/OnlyAdmins.php), and every report the look for a ban ([`Bans`](../app/Services/Kills/Bans.php)). Every answer passes [`SecurityHeaders`](../app/Http/Middleware/SecurityHeaders.php), which runs for every request. |
| Least privilege | A token may only report kills, end itself and delete the account it belongs to (`ability:report-kills`). Sign-in asks Discord for `identify` only, and the choice of a channel for `webhook.incoming` only, which lets the site post in that one channel and read nothing there. A sub-admin can only look up, ban and unban. The app and its installer run as the person, without administrator rights. On the machine every process of the application runs as `www-data`, root owns the code, and only `storage`, `bootstrap/cache` and `public/ship-images` are writable ([`Dockerfile`](../Dockerfile)). Workflows may at most read the repository. Only the job that publishes the app's release may write to it; CodeQL and the Scorecard may write their findings, and the Scorecard may sign its results. Each R2 token is for one bucket (README, "Backups" and "Pilot pictures"). |
| Separation of privilege | Connecting needs both the app, with its device code and key, and the signed-in person who approves. A kill is confirmed only with the reports of two accounts, the killer's and the victim's. A pilot is proved with the account and with the RSI profile. A full admin needs the role, which only somebody with access to the machine gives, and a recent sign-in with Discord. A change needs its author and another maintainer. README.md's setup of the backup bucket locks fresh copies for 7 days, so that not even the site's key can delete them. |
| Least common mechanism | The app's API shares no session with the browser. The small public answers in [`routes/stateless.php`](../routes/stateless.php) have no session and no cookies. Each PC has its own key, each account its own limits. Under Octane, nothing about a request is kept in static properties ([`tests/Feature/Hosting/OctaneStateTest.php`](../tests/Feature/Hosting/OctaneStateTest.php)). Backups and pictures are in separate buckets with separate tokens. |
| Open design | The code of the site and the app is public under the MIT License. The signing scheme and the rules of the board are in the code. No account, token or PC depends on keeping the code secret, only on the keys and tokens. The automatic limits against made-up kills are the one thing these documents leave out on purpose, so that nobody plays up to them. |
| Psychological acceptability | No password is typed into the app: the person compares a code and presses "Yes, connect it". The page says what to do when the code differs. The app shows one problem at a time, with one thing to do ([`internal/engine/engine.go`](../windows-app/internal/engine/engine.go)). Refusals of the API say what happened and what to do, such as "Connect this PC again" or a link to verify a pilot. Somebody who is banned reads that on every page and in the app, and until when; the pages say whom to write to. |

One more rule applies across them: defence in depth. The app filters kills, and the site
filters them again. The app keeps its token for one site only, and the token still needs the
PC's signature. The pages escape every text, and the Content Security Policy would block a
script that got through.

### Input validation

Every input from outside is checked against what is allowed, an allowlist, and refused when it
does not fit. Four inputs are cleaned instead of refused: the PC's name, from which invisible
characters are removed; texts from the telemetry, from which control characters are removed before
they are cut to 96 characters; the page named with feedback, which is left out when it is no page
of this site; and the name a player gives a channel in Discord, which becomes one line without
characters that turn the direction of a text around, 40 characters at most
([`ChannelNameRequest`](../app/Http/Requests/ChannelNameRequest.php)).

| Input | Checked in | What is allowed |
| --- | --- | --- |
| Kill reports | [`KillReportRequest`](../app/Http/Requests/KillReportRequest.php) | The app's version: numbers with dots and an optional suffix, 32 characters at most. The server: `LIVE`, `HOTFIX`, `PTU`, `EPTU` or `TECH-PREVIEW`. Game numbers: up to 24 digits, as text. Times: exactly `2026-01-31T09:08:07.065Z`. Class names: letters, digits, `_` and `-`, up to 96. The reason: the same, up to 32. Pilot names: letters, digits, `_` and `-`, up to 60, and not the name of a removed pilot. The key: 64 hexadecimal digits, each once in a report. Place texts: no control characters, up to 96 (a station's name up to 80), and 8 levels at most. At most 50 kills and 3,000 values in all, counted before the rules are applied. Fields that are not listed are not stored. |
| Connecting | [`AppLinkRequest`](../app/Http/Requests/AppLinkRequest.php), [`AppLinkTokenRequest`](../app/Http/Requests/AppLinkTokenRequest.php), [`ConnectAppRequest`](../app/Http/Requests/ConnectAppRequest.php) | The PC's name: up to 64 characters. The PC's key: 32 bytes in base64. The device code: 64 hexadecimal digits. The short code: 16 characters at most, of which only letters and digits are kept. |
| Pages and forms | [`routes/`](../routes/), [`ReadsQueryText`](../app/Http/Controllers/Concerns/ReadsQueryText.php), [`VerifyPilotRequest`](../app/Http/Requests/VerifyPilotRequest.php), [`PreferencesRequest`](../app/Http/Requests/PreferencesRequest.php) | Numbers where a number is expected. Ship picture files: 64 hexadecimal digits and `small` or `large`. Search text: no control characters, 100 characters at most, and used in the database only as a bound value. The language: one of the nine. The page to return to: a path of this site and nothing else. |
| Feedback and the admin pages | [`FeedbackRequest`](../app/Http/Requests/FeedbackRequest.php), [`Admin/`](../app/Http/Controllers/Admin/), [`Webhook`](../app/Services/Discord/Webhook.php) | Feedback: a problem or an idea, 5 to 2,000 characters. The page it is about: a path of this site, 251 characters at most. The browser: cut to 250. An account: its number, or the random number of a deleted one. The length of a ban: one of nine. The address of a webhook: `https://`, `discord.com` or one of Discord's other names for it (`discordapp.com`, `ptb.` and `canary.`), a number and a secret of letters, digits, `_` and `-`. The site takes only the last two from it, and always asks `discord.com`. |
| Answers of other services | [`AppReleases`](../app/Services/AppReleases.php), [`ShipPictures`](../app/Services/Ships/ShipPictures.php), [`CitizenPage`](../app/Services/Rsi/CitizenPage.php), [`RsiPictures`](../app/Services/Rsi/RsiPictures.php), [`PictureMaker`](../app/Services/Pictures/PictureMaker.php), [`DiscordSignInController`](../app/Http/Controllers/DiscordSignInController.php), [`Channels`](../app/Services/Discord/Channels.php) | Releases: published, no pre-release, a tag `windows-v` with three numbers, an uploaded installer of the expected name at an `https://` address, and a SHA-256 digest. Ship pictures: listed hosts, HTTPS, 15 MB and 16 million pixels at most, JPEG, PNG or WebP by their header. Pilot pictures: RSI's listed hosts, HTTPS, 2 MB and 4 million pixels at most. Organization ids: letters, digits, `_` and `-`, up to 32. The name from Discord: cut to 64 characters. A webhook from Discord: like one that is typed in, and the numbers of its server and channel only when they are up to 25 digits. |
| The game's files and telemetry, in the app | [`internal/gamelog/`](../windows-app/internal/gamelog/), [`internal/game/telemetry.go`](../windows-app/internal/game/telemetry.go), [`internal/tracker/tracker.go`](../windows-app/internal/tracker/tracker.go) | A line counts only when it starts with a valid time and matches one of a few narrow patterns. Lines longer than 32 KiB are skipped, and broken UTF-8 is replaced. The options file is read up to 4 MiB, and a passphrase only of visible ASCII, 128 characters at most. A ship class from the telemetry must match the site's pattern. |
| Answers of the site, in the app | [`internal/api/client.go`](../windows-app/internal/api/client.go), [`internal/update/update.go`](../windows-app/internal/update/update.go) | JSON of 1 MiB at most. Addresses only with `https://`. An installer only at this repository's release address, with a version of plain numbers and a checksum of 64 hexadecimal digits. |

### Hardening

#### The site

These headers are on every answer, error pages included
([`SecurityHeaders`](../app/Http/Middleware/SecurityHeaders.php)). This is what
`curl -sI https://sc-killboard.com/` showed on 19 December 2026:

```text
content-security-policy: default-src 'self'; script-src 'self'; style-src 'self';
  style-src-attr 'unsafe-inline'; img-src 'self' data: https://img.sc-killboard.com
  https://cdn.discordapp.com; font-src 'self'; connect-src 'self'; manifest-src 'self';
  frame-src 'none'; object-src 'none'; base-uri 'self'; form-action 'self';
  frame-ancestors 'none'; upgrade-insecure-requests
strict-transport-security: max-age=31536000
x-content-type-options: nosniff
x-frame-options: DENY
referrer-policy: strict-origin-when-cross-origin
permissions-policy: accelerometer=(), camera=(), display-capture=(), geolocation=(),
  gyroscope=(), magnetometer=(), microphone=(), midi=(), payment=(), usb=()
cache-control: no-cache, private, no-transform
```

- `style-src-attr 'unsafe-inline'` allows `style=""` attributes, which Vue's server-rendered
  markup sets; `<style>` elements stay forbidden. There is no inline script.
- Pages a visitor has left are encrypted in the browser's history
  (`INERTIA_ENCRYPT_HISTORY` in [`fly.toml`](../fly.toml)). The browser throws the key away at
  sign-out, so that its Back button does not show the account of somebody who has left.
- `no-transform` keeps a proxy, such as Cloudflare's, from adding scripts that the policy would
  block.
- HTTPS: Fly.io redirects plain HTTP to HTTPS (`force_https` in [`fly.toml`](../fly.toml)), and
  HSTS keeps browsers on HTTPS for a year. The header has no `includeSubDomains` and no
  `preload`.
- Cookies: reading the board sets none. A session starts with the first thing worth
  remembering, such as a sign-in
  ([`StartSessionWhenNeeded`](../app/Http/Middleware/StartSessionWhenNeeded.php)). The session
  cookie is `Secure`, `HttpOnly` and `SameSite=Lax`, ends after 120 minutes without a visit
  ([`config/session.php`](../config/session.php)), and is encrypted with the site's key, like
  every cookie but the one with the chosen language. The form token's cookie, `XSRF-TOKEN`, is
  `Secure` and `SameSite=Lax`. Signing in starts a new session.
- The admin pages: a browser stays signed in for a long time, and for them that is too long. They
  need a sign-in with Discord in this session that is at most 12 hours old
  ([`OnlyAdmins`](../app/Http/Middleware/OnlyAdmins.php)). Their texts are given to no other page.
- The app's API answers with `Access-Control-Allow-Origin: *`, Laravel's default for `api/*`.
  It takes no cookies, so a page of another site can do there only what anybody can do without
  a token and the PC's key.
- Where the visitor's address comes from: `Fly-Client-IP`, which only Fly's proxy sets, and
  `CF-Connecting-IP` only when the connection came from Cloudflare's address ranges.
  `X-Forwarded-For` is never used ([`ClientIp`](../app/Support/ClientIp.php)).

Rate limits, in requests a minute ([`RateLimitServiceProvider`](../app/Providers/RateLimitServiceProvider.php)).
A visitor is counted by network address, IPv6 addresses by their `/64`.

| Limit | Per | A minute | For |
| --- | --- | --- | --- |
| `pages` | visitor | 240 | Pages that read the database; not the cached first page of the board |
| `sign-in` | visitor | 10 | Sign-in with Discord, and the way back from choosing a channel |
| `search` | visitor | 60 | The search page |
| `suggestions` | visitor | 120 | Search suggestions |
| `app-link` | visitor | 10 | Starting to connect an app |
| `app-link-poll` | visitor | 60 | The app asking for its token |
| `app-release` | visitor | 30 | The newest app |
| `app-api` | account | 120 | Session and kills, with any number of PCs |
| `connect` | account | 20 | The connect page |
| `verify` | account | 6 | Verifying a pilot |
| `channels` | account | 20 | Choosing a channel in Discord for kills, naming it, inviting others to it, joining one, and stopping it |
| `feedback` | account | 6 | Sending feedback |
| `admin` | account | 120 | The admin pages |

Other limits, from [`config/killboard.php`](../config/killboard.php) and the code: 50 kills in a
report; 100 RSI profile look-ups a day because of one account's reports; 50 look-ups a day of
ships nobody has heard of, for all reports together; 10 requests a minute to RSI from all
machines together, and as many again only for people who verify a pilot; 20 times feedback a day and
ten channels in Discord for each account, those it was invited to included, and 500 invited players
for each channel. While Discord is away or asks the site to slow down, the site asks it nothing;
when it wants fewer messages in one channel, only those wait.

The machine:

- Bodies of 1 MB at most ([`docker/octane/Caddyfile`](../docker/octane/Caddyfile)), and the
  same in PHP, where uploads are off ([`docker/php.ini`](../docker/php.ini)). A request may run
  30 seconds, and a worker starts afresh after 500 requests.
- The web server never serves dotfiles or PHP files, names no version of itself or of PHP, and
  has its admin interface off. The rendering server listens on `127.0.0.1` only. Debug mode
  and Inertia's development tools, which would record requests, are off in
  [`fly.toml`](../fly.toml).
- The code belongs to root and the application runs as `www-data`. The build fails when a
  `.env` file would be in the image; the secrets come from Fly.io when the machine starts
  ([`docker/entrypoint.sh`](../docker/entrypoint.sh)).
- The web server's log keeps no query string, no headers and no addresses. A query the database
  refuses is logged without its values
  ([`bootstrap/app.php`](../bootstrap/app.php)).
- Every 15 minutes a copy of the database goes to a private bucket, which README.md,
  "Backups", says to lock for 7 days. A workflow checks every day that the copies are recent
  ([`.github/workflows/backup-check.yml`](../.github/workflows/backup-check.yml)). The copies
  leave out the sessions.

#### The app

- The installer asks for no administrator rights (`RequestExecutionLevel user` in
  [`build/installer.nsi`](../windows-app/build/installer.nsi)). It installs into
  `%LOCALAPPDATA%\Programs\SC Killboard` and writes only into the person's own part of the
  registry. Updates install the same way.
- The window's page may load only its own files:
  `default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self';
  connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'`
  ([`cmd/sc-killboard/bridge.go`](../windows-app/cmd/sc-killboard/bridge.go)).
- The site's address is set when the release is built. A release build does not read the
  variable `SC_KILLBOARD_URL` that development builds use
  ([`cmd/sc-killboard/develop.go`](../windows-app/cmd/sc-killboard/develop.go) is left out of
  it).
- Requests to the site time out after 20 seconds. A download of an update is 256 MiB at most,
  follows at most 5 redirects, only to `https://` addresses, and times out after 15 minutes.
- The app's own files are in `%APPDATA%\SC Killboard` and `%LOCALAPPDATA%\SC Killboard`. Its
  settings and its waiting kills are each replaced in one step, so a crash never leaves half a
  file ([`internal/files/files.go`](../windows-app/internal/files/files.go)). Its log holds
  technical messages only, without names, ids, codes, the passphrase or the token, and starts
  afresh at the next start when it is over 1 MiB.
- Of the telemetry, one frame in 500 ms at most is decoded; the others are dropped before. Fields
  that the app's copy of the telemetry schema does not name are thrown away, the wallet balance
  among them ([`internal/telemetry/client.go`](../windows-app/internal/telemetry/client.go)).

### Credentials

| Credential | What it is for | Where it is kept | How it ends or is replaced |
| --- | --- | --- | --- |
| Discord sign-in | Who a person is | At Discord. The site keeps the Discord account number, name and picture, no password and no Discord token. | Signing out ends the session. Deleting the account ends everything; during a ban the number stays until the ban is over. |
| Session and "remember me" cookies | Keeping a person signed in | In the browser, encrypted; sessions in the database | Signing out; 120 minutes without a visit for the session; deleting the account. A ban ends neither: the person stays signed in and reads there how long it lasts. |
| The app's token | One PC reporting kills for one account | On the PC in Windows' Credential Manager, under the site's host name. On the site only its SHA-256 hash, allowed only to report kills, end itself and delete the account it belongs to, without expiry. | Disconnect on the account page or in the app, or delete the account. Connecting the PC again gives it a new token. A ban leaves it: the app asks with it how long the ban lasts, and nothing it reports counts. |
| The PC's key, Ed25519 | Signing every request of the PC | The secret half on the PC, beside the token; the public half on the site, beside the token's hash | It ends with its token. Connecting again makes a new key pair. |
| Device code and short code | Connecting one PC | The device code in the app's memory, and as a SHA-256 hash on the site | 15 minutes. The link is deleted when the token is handed out; expired links are deleted every day. |
| The code for verifying a pilot | Proving a pilot through the RSI profile | On the account, hidden from every page but the person's own | A new one after each verification. |
| A webhook of a channel in Discord | Posting in that one channel | In the database, its secret half encrypted with `APP_KEY`; in the queue, in the encrypted job that deletes it. No page shows it, also not to an admin. | Stopping the posts or deleting the account; the site then has Discord delete it. One that an admin made by hand, for feedback, stays in Discord until somebody deletes it there. Whoever runs a channel can delete its webhook at any time, and the site then stops using it. |
| The telemetry passphrase | The game's own | In the game's options, or in `user.cfg` and its backup when the player wrote it there; in the app's memory only | Changed in the game. The app reads it again before every attempt to connect. |
| The site's secrets: `APP_KEY`, `DISCORD_CLIENT_SECRET`, `DATABASE_URL`, the R2 keys for backups and pictures, `NIGHTWATCH_TOKEN` | Encryption, sign-in, the database, the buckets, monitoring | In Fly.io's secret store; never in the repository or the image | `fly secrets set` or `fly secrets import`. The machine reads them when it starts, so a new value needs no new build. A new `APP_KEY` can be set with the old one in `APP_PREVIOUS_KEYS`, so cookies and webhooks encrypted with the old key can still be read ([`config/app.php`](../config/app.php)). |
| `FLY_API_TOKEN` | Deploying | A secret of the GitHub repository | Replaced in the repository's settings. |

Credentials are kept apart from settings and data. Nothing in
[`config/killboard.php`](../config/killboard.php) is secret, and the app's settings file holds
no token ([`internal/settings/settings.go`](../windows-app/internal/settings/settings.go)).

The algorithms, and where each is chosen:

| Use | Algorithm | Where |
| --- | --- | --- |
| Signatures of the app's requests | Ed25519: libsodium on the site, Go's `crypto/ed25519` in the app | [`VerifyAppSignature`](../app/Http/Middleware/VerifyAppSignature.php), [`internal/api/sign.go`](../windows-app/internal/api/sign.go) |
| The body in a signature, kill keys, device codes and tokens on the site, installer checksums, names of ship pictures | SHA-256 | the same files, [`internal/tracker/tracker.go`](../windows-app/internal/tracker/tracker.go), [`AppLinkController`](../app/Http/Controllers/Api/AppLinkController.php), Sanctum, [`internal/update/update.go`](../windows-app/internal/update/update.go), [`ShipPictures`](../app/Services/Ships/ShipPictures.php) |
| Recognising a Discord account again without keeping its number | HMAC-SHA-256 with `APP_KEY` | [`app/Services/Kills/`](../app/Services/Kills/) |
| Cookies, the secret half of webhooks | AES-256-CBC with `APP_KEY`, Laravel's encrypter | [`config/app.php`](../config/app.php), [`DiscordChannel`](../app/Models/DiscordChannel.php), [`DeleteWebhook`](../app/Jobs/DeleteWebhook.php) |
| Connections | TLS 1.2 or 1.3. A visitor's connection ends at Cloudflare's proxy, which connects to Fly.io over TLS again; Fly.io issues and renews its own certificates | README, "Domain"; the live headers (`server: cloudflare`) |
| Random values | `random_bytes` and `random_int` in PHP, `crypto/rand` in Go | [`AppLinkController`](../app/Http/Controllers/Api/AppLinkController.php), [`internal/api/sign.go`](../windows-app/internal/api/sign.go) |

The text the app signs starts with its version, `sc-killboard-app-v1`, and signing and checking
are each one function. Moving to another signature algorithm means a new version of that text
in both places, a release that the site requires of every app (the minimum version), and a new
key for each PC, which it gets by connecting again.

### Common weaknesses

These are common weaknesses of the CWE list that can touch a site and an app of this kind, and
how each is countered. CWE is MITRE's list of kinds of weakness, and each has a number.

| Weakness | How it is countered |
| --- | --- |
| Cross-site scripting (CWE-79) | Vue escapes every text. The site's pages use no `v-html`. Besides what Inertia writes, the HTML template's one raw output is structured data for search engines, encoded so that it holds no `<`, `>`, `&` or quote ([`app.blade.php`](../resources/views/app.blade.php)). The Content Security Policy allows only the site's own scripts. |
| SQL injection (CWE-89) | Queries are built with Laravel's query builder. Where a query has a raw part, the values in it are bound, and the raw text comes from the code ([`Lookup`](../app/Services/Lookup.php)). |
| Cross-site request forgery (CWE-352) | Every form of a signed-in person needs the form token. The choice of language needs Inertia's header, which another site's page cannot add here. The session cookie is `SameSite=Lax`. The app's API takes no cookies. The answer about a chosen channel counts only with the state that this session and this account were given, and once. |
| Missing or wrong authorisation (CWE-862, CWE-863) | Pages that change something are behind a sign-in. A person finds only their own tokens and links. A token may only report kills, end itself and delete the account it belongs to. A report is about the reporting account's own pilot, and another account's pilot is refused. The admin pages and what each role may do there are checked in one place, for every request ([`routes/web.php`](../routes/web.php), [`OnlyAdmins`](../app/Http/Middleware/OnlyAdmins.php)). |
| Improper authentication (CWE-287) | Discord's sign-in, with the state of the sign-in checked. The app: a token and a signature of the PC that was connected. |
| Session fixation (CWE-384) | The session gets a new id at sign-in; signing out ends it and its form token. |
| Clickjacking (CWE-1021) | `X-Frame-Options: DENY` and `frame-ancestors 'none'`. |
| Open redirect (CWE-601) | After the choice of language the site returns to the page it was chosen on, and takes only a path of this site for it ([`PreferencesRequest`](../app/Http/Requests/PreferencesRequest.php)). So does the feedback page for the page somebody came from ([`FeedbackRequest`](../app/Http/Requests/FeedbackRequest.php)). The site's other host names send a visitor to the same path at `APP_URL` ([`RedirectToOwnAddress`](../app/Http/Middleware/RedirectToOwnAddress.php)). The app opens only `https://` addresses. |
| Server-side request forgery (CWE-918) | The site asks only fixed addresses in its code and configuration. Picture addresses, which come from other services, are fetched only from listed hosts, over HTTPS, with three redirects at most, each checked against the list again. What a visitor or an app sends can only be a checked name in a request to a fixed host; it never chooses the host. Of the webhook address an admin types in, only its number and its secret are used, in a request to `discord.com` that follows no redirect. |
| Text that becomes something else where it is shown (CWE-116) | In a message in Discord, the characters with a meaning there are escaped in names and texts, and the message pings nobody, whatever it says ([`DiscordText`](../app/Services/Discord/DiscordText.php), [`DiscordApi`](../app/Services/Discord/DiscordApi.php)). |
| Path traversal (CWE-22) | A ship picture's file name must be 64 hexadecimal digits and `small` or `large`. The web server never serves dotfiles or PHP files. Cleaning the page cache follows no link out of its folder ([`PrunePageCacheTest`](../tests/Feature/Hosting/PrunePageCacheTest.php)). |
| OS command injection (CWE-78) | The site runs one kind of outside program, Postgres' own tools for backups, with a list of arguments and no shell, and the database password in the environment ([`DatabaseDump`](../app/Services/Backups/DatabaseDump.php)). The app starts only the installer it downloaded and checked. |
| Unrestricted upload (CWE-434) | Nothing is uploaded: PHP's uploads are off. Pictures are fetched by the site, checked by their header and drawn anew as WebP. |
| Uncontrolled resource use (CWE-400, CWE-770) | Rate limits. Bodies of 1 MB, 50 kills a report. Pictures limited in bytes and pixels before they are unpacked. Timeouts on every outside request. In the app: answers of 1 MiB, lines of 32 KiB, the options file read to 4 MiB, and 64 kills at most held while the log has not yet said who is playing. |
| Exposure of sensitive information, in logs too (CWE-200, CWE-532) | The web server's log drops query strings, headers and addresses. A refused query is logged without its values. An error about Discord never contains the address of the webhook. The log of what happens with accounts holds numbers and no names. The app's log holds no names, ids, codes, passphrase or token, and its errors never contain the token. The account number from the game's login line is not kept. |
| Unsafe deserialisation (CWE-502) | Sessions are stored as JSON. The app reads JSON into fixed types, and telemetry into the schema's own types. |
| Download of code without an integrity check (CWE-494) | The app installs a download only when it comes from this repository's release address and its SHA-256 is the one GitHub computed for the published installer. |
| Hard-coded credentials (CWE-798) | No credential of the live site is in the repository or the image; the passwords in CI and in Sail are for throwaway test databases. Secrets come from Fly.io's secret store and the repository's secrets. |
| Race conditions (CWE-362) | One request at a time works on a vehicle, with a lock. The token of a link is handed out to whoever deletes the link, so only once. Approving a code is one conditional update, so of two people only one succeeds. |
| A vulnerable dependency (CWE-1395) | `composer audit` and `npm audit` in CI, `govulncheck` for the app, Dependabot each week, lock files, and base images pinned to a digest. |

### What is left out of the model

- **The game and CIG's services.** Star Citizen, its telemetry service, CIG's SDK, RSI's website
  and the RSI Launcher are not reviewed here. A weakness there goes to CIG.
- **The services the site runs on.** Fly.io, Cloudflare, Discord, GitHub and the Star Citizen
  Wiki are trusted to do what they promise.
- **A PC that somebody else controls**, and programs that run under the person's own Windows
  account.
- **A person who reports false kills with their own PC and key.** The model makes this costly
  and limited, not impossible; the owner removes what is found.
- **A banned person with another Discord account and another pilot.**
- **The people who run the site.** An admin is trusted with what the role allows; the log shows what
  they did.
- **What happens to a message once it is in Discord**, and who can read the channel.
- **A person who approves somebody else's code** after the page told them to compare it.
- **PCs connected before requests were signed**, until they are connected again.
- **Floods larger than the rate limits and one machine can take.**

### The assurance case

The top claim: the site and the app keep promises 1 to 13 against the threats above. Each row is
one promise: the claim, the argument why it holds, and the evidence in the code and the tests.

| Claim | Argument | Evidence |
| --- | --- | --- |
| 1. Only finished kills leave the PC. | The app's client sends only reports, built from a few fields; the parser keeps only the lines it needs and drops the rest; the site stores only the fields it lists. | [`internal/api/client.go`](../windows-app/internal/api/client.go), [`internal/api/types.go`](../windows-app/internal/api/types.go), [`internal/gamelog/parser.go`](../windows-app/internal/gamelog/parser.go). Tests: `TestSendKillsSendsExactlyTheContract`, `TestParseNeverKeepsTheAccountID`, `TestTheWalletBalanceIsThrownAway`; [`KillReportTest`](../tests/Feature/Api/KillReportTest.php) "stores only the fields it knows". |
| 2. The app connects only to the site, the game at `127.0.0.1` and GitHub's releases. | The site's address is built in and must be HTTPS; the telemetry address must be on this PC; downloads start only at the release address; pages open only for `https://` addresses. | `trustworthy` and `webAddress` in [`internal/api/client.go`](../windows-app/internal/api/client.go), `Run` in [`internal/telemetry/client.go`](../windows-app/internal/telemetry/client.go), `Origin` in [`internal/update/update.go`](../windows-app/internal/update/update.go). Tests: `TestOnlyEncryptedOrLocalAddresses`, `TestNewestNeedsNoTokenAndDropsAddressesWithoutEncryption`, `TestClientOnlyTalksToThisComputer`, `TestDownloadTakesInstallersFromTheOriginOnly`, `TestDownloadFollowsEncryptedRedirectsOnly`. |
| 3. The passphrase stays on the PC. | It is read from the game's `user.cfg` or options before each attempt, held in memory, sent only with the call to the address on this PC, and no log line names it. | `TelemetryPassphrase` in [`internal/game/telemetry.go`](../windows-app/internal/game/telemetry.go), [`internal/telemetry/client.go`](../windows-app/internal/telemetry/client.go), [`internal/engine/engine.go`](../windows-app/internal/engine/engine.go). Tests: `TestClientOnlyTalksToThisComputer`, `TestClientAsksForThePassphraseAgainUntilItFits`, `TestThePassphraseInUserCfg`, `TestTheGamesOwnOptions`. |
| 4. One setting of the game, only when asked. | `EnableTelemetry` runs only when the person asks: from the window's button, or with the flag `-enable-telemetry` of the development tool `killboard-cli`. It rewrites one line and keeps the first copy of the file. Whether the game runs is read from program names. | [`internal/game/telemetry.go`](../windows-app/internal/game/telemetry.go), [`internal/engine/choices.go`](../windows-app/internal/engine/choices.go), `Running` in [`internal/game/system_windows.go`](../windows-app/internal/game/system_windows.go). Tests: `TestEnableTelemetry`, `TestTheFirstBackupOfTheSettingsStays`, `TestSwitchingTelemetryOn`. |
| 5. A token is worth nothing without the PC. | Every request is signed over its method, path and body; the site checks the signature against the key stored with the token, before the request does anything. The token is kept per host and hashed on the site. | [`VerifyAppSignature`](../app/Http/Middleware/VerifyAppSignature.php), [`internal/api/sign.go`](../windows-app/internal/api/sign.go), [`internal/secret/secret_windows.go`](../windows-app/internal/secret/secret_windows.go). Tests: [`SignedRequestTest`](../tests/Feature/Api/SignedRequestTest.php), [`SessionTest`](../tests/Feature/Api/SessionTest.php) "does not take a browser session for a token", `TestRequestsAreSignedByTheConnectedPC`, `TestErrorsNeverContainTheToken`. |
| 6. Nobody connects a PC to your account but you. | A link needs the secret device code and the approval of a signed-in person; the approval and the hand-out of the token are each one conditional change in the database. | [`AppLinkController`](../app/Http/Controllers/Api/AppLinkController.php), [`ConnectAppController`](../app/Http/Controllers/ConnectAppController.php). Tests: [`AppLinkTest`](../tests/Feature/Api/AppLinkTest.php) "hands out the token exactly once", "does not know other device codes", "protects everything but connecting and the newest version"; [`ConnectAppTest`](../tests/Feature/Account/ConnectAppTest.php) "never gives a PC to a second person", "does not approve an expired code", "needs a signed-in person". |
| 7. Only this project's releases are installed. | The release address is a constant of the app; the checksum is GitHub's digest of the uploaded installer, read by the site; the file is checked as it arrives and deleted when it does not match. | [`internal/update/update.go`](../windows-app/internal/update/update.go), [`AppReleases`](../app/Services/AppReleases.php), the job `release` in [`windows-app.yml`](../.github/workflows/windows-app.yml), [`build/installer.nsi`](../windows-app/build/installer.nsi). Tests: `TestDownloadRefusesADamagedInstaller`, `TestADownloadThatFailsIsNeverInstalled`, [`ReleaseTest`](../tests/Feature/Api/ReleaseTest.php) "offers only a published release of the app whose installer has a checksum". |
| 8. The board says what is confirmed and what is not. | Validation by allowlist; the ingestor applies the rules again; a kill is made from its stored reports, is confirmed only with both sides from two accounts, and is held against automatic limits. A ban on the account or on the pilot is looked up before anything is stored. | [`KillReportRequest`](../app/Http/Requests/KillReportRequest.php), [`KillIngestor`](../app/Services/Kills/KillIngestor.php), [`KillMerger`](../app/Services/Kills/KillMerger.php), [`Standings`](../app/Services/Kills/Standings.php), [`Bans`](../app/Services/Kills/Bans.php). Tests: [`KillReportTest`](../tests/Feature/Api/KillReportTest.php), among them "does not count a kill on the word of bystanders", "does not let one account be the killer and the victim", "does not let a stranger who claims the number rewrite a kill"; [`ModerationTest`](../tests/Feature/ModerationTest.php); [`BanTest`](../tests/Feature/BanTest.php) "keeps the pilots of a banned account from reporting with another account", "lets a banned pilot confirm no kill, with whichever account". |
| 9. Pages run only the site's own scripts. | One middleware for every request sets the policy; pages escape text; pictures come from the site's own copies. | [`SecurityHeaders`](../app/Http/Middleware/SecurityHeaders.php), [`bootstrap/app.php`](../bootstrap/app.php). Tests: [`OwnPicturesTest`](../tests/Feature/Pictures/OwnPicturesTest.php) "lets browsers load pictures from its own bucket and from Discord, and no longer from RSI", [`TooManyRequestsTest`](../tests/Feature/Hosting/TooManyRequestsTest.php). [`scripts/smoke.sh`](../scripts/smoke.sh) checks the headers of the built image in CI and of the live site after every deploy. |
| 10. Signing in shares little; reading shares nothing. | Socialite is asked for the scope `identify` only, and the account stores three fields from it. A session starts only when there is something to remember. | [`DiscordSignInController`](../app/Http/Controllers/DiscordSignInController.php), [`User`](../app/Models/User.php), [`StartSessionWhenNeeded`](../app/Http/Middleware/StartSessionWhenNeeded.php). Tests: [`DiscordSignInTest`](../tests/Feature/Account/DiscordSignInTest.php) "asks Discord for the public profile and nothing else", [`SessionWhenNeededTest`](../tests/Feature/Hosting/SessionWhenNeededTest.php) "sets no cookie for a visitor who is not signed in"; `smoke.sh`. |
| 11. You can undo what you started. | Disconnecting deletes the token; deleting the account deletes tokens, links, sessions, feedback and channels in one transaction and keeps only a random number on the reports; during a ban it keeps what the ban needs, and a daily job deletes that when the ban is over. | [`AccountController`](../app/Http/Controllers/AccountController.php), [`AccountRemoval`](../app/Services/AccountRemoval.php), [`SessionController`](../app/Http/Controllers/Api/SessionController.php), `Disconnect` in [`internal/engine/account.go`](../windows-app/internal/engine/account.go). Tests: [`AccountTest`](../tests/Feature/Account/AccountTest.php) "disconnects an app", "does not disconnect an app of somebody else", "deletes the account but not the history"; [`BanTest`](../tests/Feature/BanTest.php) "outlives the account when its owner deletes it, with nothing about the person but what it needs"; [`SessionTest`](../tests/Feature/Api/SessionTest.php) "disconnects only the app that asks". |
| 12. Kills go to Discord only where their player chose. | A channel is added only by the answer to a choice that this session and this account asked for, or when the signed-in player agrees to an invitation; whether a guest is still one is looked up again before each message; only a kill that the player's own app has just reported as theirs is posted; the secret half of the webhook is encrypted, hidden from every page and left out of every error. | [`ChannelPicker`](../app/Services/Discord/ChannelPicker.php), [`ChosenChannel`](../app/Services/Discord/ChosenChannel.php), [`Invitations`](../app/Services/Discord/Invitations.php), [`KillAnnouncer`](../app/Services/Discord/KillAnnouncer.php), `isTheirNewKill` in [`KillIngestor`](../app/Services/Kills/KillIngestor.php), [`DiscordChannel`](../app/Models/DiscordChannel.php), [`DiscordApi`](../app/Services/Discord/DiscordApi.php). Tests: [`PostKillsTest`](../tests/Feature/Discord/PostKillsTest.php) "posts a new kill in every channel its pilot has chosen, and in nobody else's", "posts only what the killer's own app says"; [`InvitationTest`](../tests/Feature/Discord/InvitationTest.php) "lets nobody join who has no use for it or no room, and says why", "no longer posts the kills of a guest who left while the message waited", "sends a guest away for good: the link they came with ends too". |
| 13. Nothing happens before you agree. | The account of somebody new is made by the answer itself; a middleware for every page holds an account that has not agreed; the kill route refuses it. In the app everything that reads or sends starts in one place, after the answer is saved. | [`AgreementController`](../app/Http/Controllers/AgreementController.php), [`AsksForAgreement`](../app/Http/Middleware/AsksForAgreement.php), [`KillReportController`](../app/Http/Controllers/Api/KillReportController.php), [`internal/engine/terms.go`](../windows-app/internal/engine/terms.go). Tests: [`AgreementTest`](../tests/Feature/Account/AgreementTest.php) "keeps nothing of a new person who does not agree", "lets an account do nothing before it agrees", "gives the session a new number once it waits for an answer, so that nobody else can give it"; [`KillReportTest`](../tests/Feature/Api/KillReportTest.php) "takes no kill from an account that has not agreed to the terms of use"; `TestNothingIsReadOrSentBeforeThePersonAgrees`, `TestNewTermsAreAskedAboutAndKillsWaitForTheAnswer`; [`build/test-installer.ps1`](../windows-app/build/test-installer.ps1). |
| 14. The age group stays on the PC. | One package asks Windows, only from the day the law applies, and only when the region in Windows is the United States. The engine keeps the answer in memory; a child counts as somebody who has not agreed, so nothing that reads the log or sends kills ever starts. | [`internal/age`](../windows-app/internal/age/age.go), [`internal/engine/terms.go`](../windows-app/internal/engine/terms.go). Tests: `TestOnlyWhomTheLawMeansIsAsked`, `TestTheAppDoesNothingForAChild`, `TestTheAccountOfAChildIsDeleted`, `TestAnAnswerFromBeforeTheAgeIsKnownIsNotEnoughForAMinor`, `TestAMinorWhoHasAgreedBeforeIsAskedForAParent`, `TestClosingTheAppIsNoAnswer`; the job `age` in [`windows-app.yml`](../.github/workflows/windows-app.yml) asks a real Windows 11 for each group. The deletion: [`AccountController`](../app/Http/Controllers/Api/AccountController.php) and [`SessionTest`](../tests/Feature/Api/SessionTest.php) "deletes the account of a child when the app asks". |

How the evidence stays current:

- Every pull request runs the site's tests on SQLite and on Postgres, Pint, `composer audit`,
  the pages' type check and build with `npm audit`, and builds the production image and checks
  it with `scripts/smoke.sh` ([`.github/workflows/ci.yml`](../.github/workflows/ci.yml)).
- A pull request that changes the app runs `gofmt`, `go vet`, `go test -race`, `govulncheck`
  and `npm audit`, the tests on Windows, and installs, starts and uninstalls the installer on
  Windows ([`.github/workflows/windows-app.yml`](../.github/workflows/windows-app.yml)). The
  seed inputs of the fuzz test of the log's parser, `FuzzParse`, run with every `go test`;
  longer fuzzing is not part of CI.
- CodeQL reads the pages, the app and the workflows on every pull request and each week
  ([`.github/workflows/codeql.yml`](../.github/workflows/codeql.yml)). It does not read PHP;
  the site's PHP is covered by its tests and `composer audit`.
- The OpenSSF Scorecard checks how the repository is kept, each week:
  <https://scorecard.dev/viewer/?uri=github.com/enigm4ticcode/sc-killboard>.
- After every deploy, `scripts/smoke.sh` checks the live site from the outside, and a workflow
  checks the backups every day.
