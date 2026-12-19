# Roadmap

This page says what SC Killboard means to do in the next year, from December 2026 to
December 2027, and what it will not do. The maintainers change it with a pull request when
their plans change, as [GOVERNANCE.md](GOVERNANCE.md) says. A wish of your own goes into an
issue: <https://github.com/enigm4ticcode/sc-killboard/issues/new/choose>.

## What it will do

**Keep up with the game.** Each patch of Star Citizen can bring new ships, new places and
new lines in `Game.log`. New ships are already recognised by themselves, without a release.
When a patch changes what the game writes, the app follows in a new release, with a test made
from the new lines.

**Make the installer easier to trust.**

- Every release of the app gets a build provenance attestation, so that anybody can check
  that this repository's workflow built it from the release's tag.
- The installer gets a code signature, so that Windows stops warning about an unknown
  publisher. The release workflow is ready for it; it needs a certificate first.
- A release of the app can be rebuilt by anybody from its tag, to the same bytes.

**Meet the OpenSSF Best Practices criteria**, first at the passing level, then at silver and
gold. That brings:

- tests that run at least 80% of the code, and later 90%, measured in CI;
- a written security review of the site and the app;
- a licence and copyright line at the top of every source file.

**Answer every report.** Bugs and wishes in issues, security problems within seven days as
[SECURITY.md](SECURITY.md) promises, and false kills and removal requests written to the
address on the site's [legal page](https://sc-killboard.com/legal).

## What it will not do

- **Upload anybody's `Game.log`, or anything but the finished kill.** The app reads the game
  on the player's PC, and only the kill leaves it.
- **Count kills of non-player ships.** The board is player versus player only.
- **Take money.** The site and the app are free, with no paid features.
- **Use more of CIG's names, logos and pictures than the fankit allows.**
- **Make an app for players on other systems.** The game runs on Windows. The Mac build of
  the app exists only for testing.
