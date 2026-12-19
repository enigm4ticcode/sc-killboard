# Governance

This page says how decisions are made in SC Killboard, who does what, how somebody becomes a
maintainer, and how the project goes on if a maintainer is gone. A maintainer is a person who
may approve and merge changes and make releases.

## How decisions are made

SC Killboard has two maintainers, each named here by their GitHub account:

- [enigm4ticcode](https://github.com/enigm4ticcode), ENIGM4 in Star Citizen, leads the
  project, owns the repository on GitHub and has the last word.
- [eugenebednik](https://github.com/eugenebednik) develops and maintains it with them.

The maintainers decide everything that the project decides itself:

- which changes are merged, and which are not;
- when a release of the app is made, and what is in it;
- which issues are taken up, and what the [roadmap](ROADMAP.md) says;
- what the site shows, and which kills it counts;
- who else becomes a maintainer.

When the two do not agree, enigm4ticcode decides.

Decisions are made in the open, in issues and pull requests on GitHub. Before a larger change,
such as a new page or a change in what counts as a kill, somebody opens an issue and says
what they plan. Anybody may say what they think there. A maintainer decides, and writes the
decision and the reason into the issue or the pull request.

Every change reaches `main` through a pull request that a maintainer who did not write it
approves, with the check `laravel-tests` passing. [CONTRIBUTING.md](CONTRIBUTING.md#pull-requests)
has the rules.

If you disagree with a decision, say why in the same issue or pull request. The maintainers
read it and may decide again. A report about somebody's conduct goes the way the
[Code of Conduct](CODE_OF_CONDUCT.md) says, never into an issue.

Some things the project cannot decide, and nobody can change them here:

- CIG's terms. CIG is Cloud Imperium Games, the company that makes Star Citizen. The site
  uses Star Citizen's names, logos and pictures only as CIG's fankit agreement allows, as
  [CONTRIBUTING.md](CONTRIBUTING.md#what-a-change-needs) says.
- The Code of Conduct, which holds for everybody here, the maintainers included.

This page changes like any other file: with a pull request, which a maintainer who did not
write it approves.

## Who does what

| Role | What they do | Who has it now |
|---|---|---|
| Maintainer | Reviews, approves and merges pull requests. Makes the releases of the app. Answers issues. Takes in the weekly updates of dependencies. Acts on reports under the Code of Conduct. | [enigm4ticcode](https://github.com/enigm4ticcode) and [eugenebednik](https://github.com/eugenebednik) |
| Lead maintainer | Sets the direction of the project, and decides when the maintainers do not agree. | [enigm4ticcode](https://github.com/enigm4ticcode) |
| Owner of the repository | Keeps the settings of the repository, its secrets and the rules on `main`, and decides who may write to it. The repository belongs to a personal account on GitHub, so only its owner has these rights; the people the owner invites may write to it, merge pull requests and make releases. | [enigm4ticcode](https://github.com/enigm4ticcode) |
| Code owner | Is asked by GitHub to review every pull request. `.github/CODEOWNERS` names the code owners. | [enigm4ticcode](https://github.com/enigm4ticcode) and [eugenebednik](https://github.com/eugenebednik) |
| Operator of the site | Keeps <https://sc-killboard.com> running: its hosting on Fly.io, its database and its domain's DNS at Cloudflare. Both are in the lead maintainer's accounts, and the other maintainer has access to both. | [enigm4ticcode](https://github.com/enigm4ticcode), with [eugenebednik](https://github.com/eugenebednik) |
| Security contact | Receives the private reports that [SECURITY.md](SECURITY.md) asks for, answers each within seven days, prepares the correction and publishes the advisory. On GitHub, only the owner of the repository can create its security advisories. | [enigm4ticcode](https://github.com/enigm4ticcode) |
| Contact for players | Answers what is written to the address on the site's [legal page](https://sc-killboard.com/legal): false kills, removal from the board, and questions about stored data. | [enigm4ticcode](https://github.com/enigm4ticcode) |
| Contributor | Sends a change as a pull request, as [CONTRIBUTING.md](CONTRIBUTING.md) says. Answers the review, and keeps the pull request up to date with `main`. | Anybody with a GitHub account. |
| Reporter | Tells the project about a bug or a wish with one of the forms at <https://github.com/enigm4ticcode/sc-killboard/issues/new/choose>, and leaves out every `Game.log` and every token. Reports a security problem privately instead. | Anybody with a GitHub account. |
| Successor | Takes over the repository if its owner dies or cannot act, as [If a maintainer is gone](#if-a-maintainer-is-gone) says. | A person the owner chose, named in the owner's GitHub settings. This page does not name them. |

## How somebody becomes a maintainer

Anybody can become a maintainer by taking part. The usual way is this:

1. You send changes that are merged, over some months, and you review other people's pull
   requests with care.
2. You show that you know what a change needs, as [CONTRIBUTING.md](CONTRIBUTING.md#what-a-change-needs)
   says, and keep to it: tests, all nine languages, plain words, and nothing of CIG's beyond
   the fankit.
3. The maintainers ask you, or you ask them, in an issue.
4. The maintainers decide, and say so in that issue.

A new maintainer then:

- signs in to GitHub with two-factor authentication;
- gets the right to write to the repository;
- is named in `.github/CODEOWNERS`;
- is named on this page, in the table above.

A maintainer is named here by their GitHub account, never by their real name.

## If a maintainer is gone

The project is meant to go on when a maintainer can no longer look after it, or no longer
wants to.

**If a maintainer stops by choice,** they say so in an issue. If the owner of the repository
stops, they hand it on first: they transfer the repository to a new owner on GitHub, or make
somebody a maintainer as the part above says.

**If eugenebednik is gone,** enigm4ticcode goes on alone. As the owner, enigm4ticcode can
change the rules on `main` in the repository's settings, so that changes can be merged
without a second maintainer until there is one again.

**If enigm4ticcode is gone,** eugenebednik can still answer issues, approve and merge the
pull requests that other people wrote, and push the tag that makes a release of the app. Their
own pull requests wait, because each needs the approval of somebody who did not write it, and
only the owner can change that rule. The site keeps running: eugenebednik has access to its
hosting on Fly.io and to its DNS at Cloudflare. The successor takes the repository over. The
owner has named a successor in the successor settings of their GitHub account. GitHub's pages
say what follows:

- [Maintaining ownership continuity of your personal account's repositories](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/repository-access-and-collaboration/maintaining-ownership-continuity-of-your-personal-accounts-repositories)
  says how a successor is named.
- [About successors](https://docs.github.com/en/repositories/creating-and-managing-repositories/access-to-repositories#about-successors)
  says what a successor may do: archive the owner's public repositories, or transfer them to
  their own account or to an organization. The process does not give the successor the
  owner's account. They ask through the GitHub Support portal, and may manage the
  repositories 7 days after they present a death certificate, or 21 days after they present
  an obituary.
- The [GitHub Deceased User Policy](https://docs.github.com/en/site-policy/other-site-policies/github-deceased-user-policy)
  says what GitHub Support may ask for, such as photo identification and a copy of the death
  certificate.

**After a transfer,** the new owner can administer the repository at once: its code, issues,
pull requests, releases, secrets and settings. Links to the old address lead to the new one.
GitHub's page [Transferring a repository](https://docs.github.com/en/repositories/creating-and-managing-repositories/transferring-a-repository)
says so. The new owner then sets the rules on `main` and `.github/CODEOWNERS` for the
maintainers who are left, and puts the repository's new address into the pages that name the
old one. The app and the site look for the app's releases at this repository's address, so
the next release of the app names the new one.

**Releases and deploys keep working.** The app's release workflow,
`.github/workflows/windows-app.yml`, builds and publishes the installer with GitHub's own
token for each run, and uses no signing key of its own: there is no private key to hand over.
A merge to `main` deploys the site with the repository secret `FLY_API_TOKEN`. If that token
ever has to be replaced, somebody with access to the Fly.io app makes a new one, and the owner
of the repository stores it.

**Anybody can go on without the maintainers.** The project's own files are under the MIT
License, so anybody may copy the repository and carry on with it under a name of their own.
CIG's names, logos and pictures are not part of that licence, as the README says.

**What can take longer than a week.** GitHub's own waiting times apply before the successor
may manage the repository: 7 days after a death certificate, 21 days after an obituary, and
however long GitHub Support takes to answer. GitHub's pages name no proof other than these
two, so for an owner who is alive but cannot act, they describe no way at all. Until the
transfer, the settings, the secrets and the rules on `main` stay as they are, the pull
requests of eugenebednik wait for a second approval, and the site goes on running.
