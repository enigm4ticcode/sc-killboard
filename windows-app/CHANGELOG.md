# Changelog of the Windows app

This file says what changed in each version of SC Killboard for Windows, newest first. Each
version is a release on <https://github.com/enigm4ticcode/sc-killboard/releases>, with the
tag `windows-v<version>`. The site has no versions of its own: each merge to `main` deploys
it, and the pull request says what changed.

It keeps to [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the version
numbers keep to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.6.0] - 2026-12-22

### Added

- SC Killboard speaks German, Spanish, French, Korean, Russian, Ukrainian and Chinese in
  simplified and traditional characters, like the website: the window, the menu next to the
  clock, the notifications and the installer. It speaks the language of your Windows, or the
  one you choose in the settings. When the website leaves out a kill, it now says why in that
  language too.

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

[Unreleased]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.6.0...HEAD
[0.6.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.5.0...windows-v0.6.0
[0.5.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.4.0...windows-v0.5.0
[0.4.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.3.0...windows-v0.4.0
[0.3.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.2.0...windows-v0.3.0
[0.2.0]: https://github.com/enigm4ticcode/sc-killboard/compare/windows-v0.1.0...windows-v0.2.0
[0.1.0]: https://github.com/enigm4ticcode/sc-killboard/releases/tag/windows-v0.1.0
