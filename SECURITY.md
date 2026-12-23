# Security

Report a security problem in SC Killboard privately. Never put it into an issue or a pull
request: both are public, and a problem that is public before it is corrected puts the
players who use the site and the app at risk.

## What counts

A security problem is a way to make the site or the Windows app do what it must not:

- Somebody signs in as another person, acts for another person's account, or connects an
  app to an account that is not theirs.
- Kills are sent for a PC or an account they do not come from, or somebody else's kills or
  pilots are changed or removed.
- The site shows or gives out something the [privacy section](https://sc-killboard.com/legal)
  says it keeps to itself, or keeps something it says it does not keep.
- A page runs a script that is not the site's own, or sends a visitor somewhere they did not
  choose.
- The app sends the site more about the person, their PC or their game than finished kills
  and what the privacy section names, or connects anywhere but this site, the game on this
  PC and this repository's releases on GitHub.
- The game's `Game.log`, the telemetry passphrase or the app's token leaves the PC, or turns
  up in a log line or an error message.
- The app's token works without the key that stays on the PC.
- The app installs an update that is not a release of this repository, or whose SHA-256 does
  not match the one the site names.
- The app reads, writes or runs something on the PC that this page does not name.
- A file of a release is not what this project's workflow built.

A false kill, a pilot on the wrong account or a request to be taken off the board is not a
security problem: write to the site, at the address on its
[legal page](https://sc-killboard.com/legal). Anything else that is wrong, such as a
wrong number, a crash or an unclear page, is an ordinary bug: open an issue at
<https://github.com/enigm4ticcode/sc-killboard/issues/new/choose>.

## A weakness in the game goes to CIG

This is an unofficial fan project, not affiliated with the Cloud Imperium group of
companies. It cannot correct anything in Star Citizen itself, in the game's telemetry or in
the game's log. If what you found is there, also when you found it through this project,
email CIG at <responsibledisclosure@cloudimperiumgames.com>. Do not describe it anywhere
in this project.

If you cannot tell on which side the problem is, report it here, privately. You are told
when it belongs to CIG.

## How to report

1. Sign in to GitHub and open
   <https://github.com/enigm4ticcode/sc-killboard/security/advisories/new>. A form opens.
2. Fill it in. Say what is affected: a page of the site, or the app and its version. Give the steps that show the problem, and what somebody could do
   with it.
3. Press **Submit report**. The report is private: it does not appear on the public pages
   of the repository.

Leave out every real passphrase and token, and every log of a real game.

If no form opens at that address, private reporting is not switched on. That is a mistake
on this project's side. Open an issue that says only that the form named in SECURITY.md
does not open, and write nothing about what you found.

## What to expect

The site and the app are made in their maintainers' own time. Reports are handled by
[enigm4ticcode](https://github.com/enigm4ticcode), who owns the repository.

1. Within seven days you get an answer that says whether the problem could be repeated and
   what happens next. If it is not a security problem of this project, the answer says so,
   and where it belongs instead.
2. The correction is made in private, in the temporary private fork that GitHub offers for
   a report, with a test that shows the problem is gone.
3. A correction of the site goes live when it is merged. A correction of the app comes as a
   new release, and the site can make every installed app update to it before it sends
   another kill.
4. Then the report is published as a security advisory on the repository's page. It names
   you as the finder, by your GitHub account, unless you ask not to be named.

Please keep the problem to yourself until then. Nobody is paid for a report: the project is
free and takes no money.

## What the app does to stay safe

The Windows app's code is in [`windows-app/`](windows-app/). These are the rules it keeps:

- It installs for one person, without administrator rights.
- It reads the game's `Game.log` and the earlier logs the game keeps in `logbackups` beside it.
  It has code that reads the game's own telemetry on this PC too, but its use is switched off
  in every app until Cloud Imperium Games has made clear whether facts from it may be sent to a
  site. It never uses the game's calls that press buttons in the cockpit.
- To find the game, it reads the end of the RSI Launcher's log for the folders the game is
  in, and looks at the list of running programs' names. It never opens the game's process.
- With telemetry in use, it finds the passphrase in the game's own options or in the game's
  `user.cfg`, keeps it in memory only, sends it to the game on this PC and nowhere else, and never writes
  it into a log.
- To switch the game's telemetry on, which it offers only while telemetry is in use, it writes
  that one setting into the game's `user.cfg`.
  The rest of the file stays as it is, and the earlier file is kept beside it.
- Of what happens in the game, it sends only finished kills, to this site. The log never
  leaves the PC.
- Its token is kept in Windows' Credential Manager and goes to no other site than the one
  it came from. When the app is connected, it makes a key that stays on the PC, and the site
  accepts the token only on requests signed with that key. A token that gets out is worth
  nothing without the PC.
- It updates itself only from this repository's releases on GitHub, only over encrypted
  connections, and keeps a download only when its SHA-256 matches the one the site names.

### Check the installer

Each release on GitHub carries the installer and its checksum, `SC-Killboard-Setup-<version>.exe.sha256`.
The installer is the very file that was tested on Windows by the release's workflow,
[`.github/workflows/windows-app.yml`](.github/workflows/windows-app.yml). To check a
download yourself, run this in PowerShell in the folder that holds it, and compare the
result with the checksum file:

```powershell
Get-FileHash .\SC-Killboard-Setup-<version>.exe -Algorithm SHA256
```

From the release after 0.3.0 on, each installer also has a build provenance attestation,
signed through GitHub Actions and Sigstore. It shows that this repository's workflow built
the file from the release's tag, and nobody could have changed it after. With the
[GitHub CLI](https://cli.github.com/), check it in the same folder:

```powershell
gh attestation verify .\SC-Killboard-Setup-<version>.exe --repo enigm4ticcode/sc-killboard
```

It says the verification succeeded only for a file that this workflow built.

From the release after 0.3.0 on, the app and its installer also carry a Windows signature,
made with Microsoft Artifact Signing, and from the release after 0.4.0 on the uninstaller
(`uninstall.exe` in the app's folder) does too. To see it, right-click the installer, choose
**Properties**, then the tab **Digital Signatures**. Windows may still say "Windows protected
your PC" while the app is new to it. Choose "More info", then "Run anyway".

You can also build the app yourself and compare. The same source gives the same files, byte
for byte, before they are signed, and each release's workflow checks this by building them a
second time on another machine. With Docker and the repository at the release's tag, run
`windows-app/build/build.sh app <version> https://sc-killboard.com`. Then
`windows-app/dist/app/SC Killboard.exe` and `windows-app/dist/app/uninstall.exe` have the
checksums that the release's notes give for them before they were signed (up to 0.4.0, the
notes give only the app's). The released files have Microsoft's signature added, so their own
checksums are others.
