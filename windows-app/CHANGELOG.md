# Changelog of the Windows app

This file says what changed in each version of SC Killboard for Windows, newest first. Each
version is a release on <https://github.com/enigm4ticcode/sc-killboard/releases>, with the
tag `windows-v<version>`. The site has no versions of its own: each merge to `main` deploys
it, and the pull request says what changed.

It keeps to [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the version
numbers keep to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- Connecting the app right after its first start works at once. Before, it could answer that the terms of use have to be
  agreed to first, although you had just agreed to them in the installer. A second click then worked.

## [0.9.0] - 2026-12-24

### Changed

- A kill appears in the list, and as a notification, when the website shows it. That is nearly always within seconds, and
  can take a while.
- Kills that could not be sent yet, for example while the website cannot be reached, are counted in one line above the
  list. Before, each of them had its own line.

## [0.8.1] - 2026-12-24

### Fixed

- The app sets itself to start with Windows only when it is not set yet. Before, it wrote that setting each time it
  opened, and a program that guards the PC could close it for that.
- While Star Citizen is still loading, the app says "Star Citizen is starting". Before, it said "Recording your
  kills" as soon as the game's program ran, long before anybody could play.
- The app always keeps the star system you are in, also through a jump point, and sends it with every kill. A kill far
  from everything now says "Pyro System", where it said that the place is unknown.
- The app notices when you are far away from the station you left, also when a quantum jump is broken off. Star Citizen
  5.0 no longer writes when a jump arrives, so a kill out there could be shown near that station.
- The app knows a station again when you come back to it. Before, you had to open your inventory there each time.
- The app learns more often which planet or moon you are at, and keeps it while you move from one area there to the next.
- The app also learns from the starmap which ship you are flying. Star Citizen 5.0 no longer always names the ship when
  you choose a destination.

## [0.8.0] - 2026-12-23

### Added

- From January 1, 2027, the app asks Windows for your age group when it starts, if your region in
  Windows is the United States: a law in California requires it. Windows answers with a group such
  as 13 to 15, never with your age. The answer stays on your PC and is not saved. If Windows says
  that you are under 13, the app reads no log and sends no kills, and has the account deleted that
  your PC is connected to. If you are under 18, it asks for a parent or guardian to agree to the
  terms of use, also if you agreed before, and remembers on your PC that they did. For everybody
  else nothing changes.

### Changed

- The terms of use now say that the law of California applies and that only courts in California can
  decide a dispute, so the app asks you to agree once more. You keep the rights that the law where
  you live gives you and that terms like these cannot take away.

## [0.7.0] - 2026-12-23

### Added

- SC Killboard has terms of use: <https://sc-killboard.com/terms>. The installer asks whether you
  agree to them and to your kills being shared, and the app asks if the installer has not. Before
  you agree the app reads and sends nothing, and if you don't, it closes. The website keeps a
  record of your answer, and you are asked again when the terms change in a way that matters.
- The settings have links to the terms of use and to "Legal and privacy".

### Changed

- Kills now come from the game's log file (Game.log) alone. The app no longer uses the game's
  telemetry, until Cloud Imperium Games has made clear whether facts from it may be sent to a
  website. The setup has one step less, and a kill leaves out your ship or the exact place when
  the log doesn't say.

## [0.6.2] - 2026-12-23

### Added

- When your account or your pilot is banned from the board, the app says so, and until when. A
  notification tells you once. Kills reported during a ban don't count, and the website hides the
  pilot's kills until the ban is over.

## [0.6.1] - 2026-12-22

### Changed

- Every program in the installer is signed now. It carried two small helper files of the tool
  that builds it, which weren't, and no longer needs them.
- Windows lists ENIGM4 as the publisher of SC Killboard among the installed apps.

## [0.6.0] - 2026-12-22

### Added

- SC Killboard speaks German, Spanish, French, Korean, Russian, Ukrainian and Chinese in
  simplified and traditional characters, like the website: the window, the menu next to the
  clock, the notifications and the installer. It speaks the language of your Windows, or the
  one you choose in the settings. When the website leaves out a kill, it now says why in that
  language too.
- A notification says when something keeps your kills from the board until you do something,
  such as connecting this PC again. Until now only the icon next to the clock and the window
  showed it. Each problem is said once while the app runs.

### Fixed

- When the app was started or updated in the middle of a game, in your second session or
  later, it didn't know who was playing: it kept your kills and said "Your kills are on hold",
  and it missed the kills of the sessions before. It now reads the logs since you started the
  game, so it knows the pilot and finds those kills too.
- When you hadn't switched the game's telemetry on, the app told you after two minutes that it
  got none, and stopped asking for good, even if you switched it on in the game later. It now
  says nothing and finds the telemetry once it is on. If your app has stopped asking for this
  reason, it asks again by itself.
- When the game refuses the saved passphrase, the app keeps saying that a restart of the game
  helps, instead of giving up on the telemetry after two minutes. It doesn't send the refused
  passphrase again and again.
- A telemetry passphrase written into the game's `user.cfg` is found too. When the game's
  options hold another one, the app tries both.
- If you say yes to "Start with Windows" and close the window before the last step, the app
  does start with Windows now.
- Kills the website can't take no longer hold up the kills after them.
- An app that starts with Windows no longer fails because a backup or a virus scanner is
  reading its files at that moment: it tries again for a few seconds.
- An update whose download stands still is given up after 30 seconds, so that you can try
  again. After an update that failed, the app looks for a newer one at once, and a newer one
  no longer shows the old failure. If an installer is gone, the app points you to the website.
- When the installer can't replace a program that is in use, it opens the old version again,
  instead of claiming that the new one is installed.
- "Windows does not let the app write into the folder of the game" is shown only when that is
  what happened.
- The window has one button for an update instead of two, and says more clearly what the
  telemetry is doing.

## [0.5.0] - 2026-12-21

### Changed

- The first start asks whether SC Killboard should start with Windows, and it does so only if
  you say yes. Until now it started with Windows unless you turned that off in the settings.
  If you have set up the app already, your choice stays as it is.
- When the game's telemetry doesn't answer for two minutes while you play, the app stops
  asking for it and records your kills from Game.log alone. A notification and a note in the
  window say so, and "Try telemetry again" asks again. Until then the app asked every few
  seconds for as long as the game ran. The choice stays when the app restarts.
- To find the game by hand, you now choose its folder instead of the file Game.log, which the
  game writes only once it runs. A folder counts as the game's when it holds the game's own
  files; a Game.log alone, or a copy of one somewhere else, doesn't. A channel you choose, such
  as LIVE, now stands for all channels beside it, like its Game.log did, so a move to PTU isn't
  missed.

### Added

- The uninstaller carries the Windows signature too, like the app and its installer, as the
  Microsoft Store asks of every program in an installer. The release's notes give its
  checksum before signing, so that you can build it yourself and compare.
- The window says so when Game.log is in a form this version can't read, so that it would
  find no kills, instead of saying nothing.

### Fixed

- The game starts a new Game.log for each session, in Arena Commander and in the universe.
  The app now reads what the game wrote into the old log after the app last looked, from the
  copy the game keeps in `logbackups`, so a kill a moment before the switch isn't lost. And
  the new log goes on with the pilot, channel and version of the old one, which the game
  names only once when it starts.

## [0.4.0] - 2026-12-19

### Added

- Each release carries a build provenance attestation, signed through GitHub Actions and
  Sigstore. It shows that the installer was built by this repository's workflow from the
  release's tag. [SECURITY.md](../SECURITY.md#check-the-installer) says how to check it.
- The app and its installer carry a Windows code signature, made with Microsoft Artifact
  Signing, so Windows names their publisher. Right-click the installer, then Properties,
  Digital Signatures, to see it.

### Changed

- The same source gives the same files, byte for byte, before they are signed: the installer
  leaves out the files' dates, and NSIS's version is fixed. Each build is made a second time
  on another machine and compared. The release's notes give the app's checksum from before
  signing, and [SECURITY.md](../SECURITY.md#check-the-installer) says how to build it
  yourself and compare.

## [0.3.0] - 2026-12-19

A forced update: older versions stop sending kills until they are updated. Their kills wait
and are sent after the update.

### Added

- The app updates itself. It asks the site for the newest version when it starts and every
  six hours, downloads the installer only from this repository's releases, checks its
  SHA-256, and deletes a file that does not match without running it (#82).
- The site can require an update. An app that is too old sends nothing and shows only the
  update screen; its kills stay on the PC and are sent after the update (#82).

## [0.2.0] - 2026-12-18

### Changed

- The app signs each request to the site with a key that it makes on this PC, and the site
  accepts the app's token only on requests signed with that key (#69).
- A ship blown up from its own controls is not reported as a kill, nor a wreck that the
  game removes (#78).
- After a quantum jump that arrives somewhere else, the app forgets the station it was at,
  so a later kill is not placed there (#77).

### Removed

- The role `own_loss`. The app already dropped such reports before sending them (#65).

## [0.1.0] - 2026-12-17

### Added

- The first release. The tray app reads the game's `Game.log` and its local telemetry as
  they are written, and reports each kill. Nothing is typed in and no log is uploaded: only
  the finished kill leaves the PC.
- The app gives way to the game, so that it keeps its use of the processor and of memory low
  while the game runs.

[Unreleased]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.9.0...HEAD
[0.9.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.8.1...windows-v0.9.0
[0.8.1]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.8.0...windows-v0.8.1
[0.8.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.7.0...windows-v0.8.0
[0.7.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.6.2...windows-v0.7.0
[0.6.2]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.6.1...windows-v0.6.2
[0.6.1]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.6.0...windows-v0.6.1
[0.6.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.5.0...windows-v0.6.0
[0.5.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.4.0...windows-v0.5.0
[0.4.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.3.0...windows-v0.4.0
[0.3.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.2.0...windows-v0.3.0
[0.2.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.1.0...windows-v0.2.0
[0.1.0]: https://github.com/enigm4ticcode/sc-killboard/releases/tag/windows-v0.1.0
