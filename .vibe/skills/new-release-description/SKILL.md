---
name: new-release-description
description: Load when the user asks what is on main, wants a release description or GitHub release body for the upcoming release of this repository, or asks what is unreleased since the latest vX.Y.Z tag (e.g. "write the release description", "what changed on main", "what is unreleased since v4.1.1"). Compares main with the latest release, proposes the next version and produces brief, paste-ready Markdown. Never publishes.
---

# Release description

Describe `main`: everything it carries that the latest published `vX.Y.Z`
release does not, and which version that delta warrants. The tag is the baseline,
not the subject. Print the Markdown; do not publish, tag, push or write a file.

## 1. Establish the baseline and the delta

```bash
git fetch --tags origin                             # local clones lag behind
git describe --tags --abbrev=0 origin/main           # baseline: newest release on main
git log --oneline <baseline>..origin/main            # the delta under review
git diff --stat <baseline>..origin/main
```

- The baseline is the newest tag reachable from `main`, not the newest tag in the
  repository: a tag cut on another branch is not a release of `main`.
- An empty delta leaves nothing to describe and no version to propose. Say so in
  one line and stop; do not dress up an empty release.
- The description covers the delta. Name the baseline tag in a `Since <tag>`
  line under the title, so the reader knows what it is compared against.

## 2. Read the sources, never guess

- This repository keeps no changelog file: the delta itself is the source.
  `git show --stat <sha>` for every commit you plan to mention. A `fix:` can
  touch only tests, a `chore:` can hide a behaviour change, and a `docs:` commit
  can carry the only description of one.
- Subjects ending in `(#NN)` are squash-merged pull requests: read the pull
  request title and body (`gh pr view NN` or the GitHub tools); they often
  describe the change better than the subject.
- `docs/docs/` is the Zensical site source, not generated output: a page there
  can be the only description of a feature, so read a docs diff before
  dismissing it as housekeeping.
- A `chore(deps):` bump of a runtime dependency (`attributes-php/strictify`,
  `attributes-php/wp-fastendpoints-contracts`) can change behaviour on its own;
  `chore(deps-dev):` bumps (mago, @wordpress/env, Pest) cannot.

## 3. Separate user-facing from housekeeping

User-facing: `feat:`/`fix:` commits touching `src/` or behaviour described in
`docs/docs/`, and any bump of the minimum PHP or WordPress version.
Housekeeping: `chore(deps-dev):`, `style:` (mago formatting), `test:`/`tests:`,
`ci:`, `skill:`, and site-only doc refreshes. Only user-facing work earns a
real bullet.

## 4. Propose the next version

Bump the baseline by semantic versioning, from the highest signal in the delta:

| Highest signal present | Bump | From `v4.1.1` |
| --- | --- | --- |
| a break of code written against the baseline | major | `v5.0.0` |
| any new attribute, parameter, endpoint feature or behaviour | minor | `v4.2.0` |
| only fixes, reworded behaviour, housekeeping | patch | `v4.1.2` |

- Read the diff, not only the commit type: a `fix:` that adds a new attribute or
  parameter is a minor bump, and a `chore:` that raises the minimum PHP version
  is a major one.
- Below `1.0`, a break takes the minor slot instead of the major one.
- Compute it rather than eyeballing it: parse `<major>.<minor>.<patch>` from the
  baseline, bump exactly one field, zero the ones after it.
- A delta with nothing user-facing earns a patch at most. An empty delta earns
  no version at all.
- If the user already named a version, use theirs and say so instead of arguing.

## 5. Shape the description

```markdown
# vX.Y.Z

One sentence on what the release changes.

Since `vA.B.C`, a <patch|minor|major> bump: <the signal that decided it>.

## Added
## Changed
## Fixed

## Breaking changes

## Housekeeping
```

- The title is the proposed version, not the baseline. The `Since` line names the
  baseline, the bump size, and the one signal that decided it, so a human can
  override the call.
- One fact per bullet, brief sentences, sentence case. Include only the sections
  that have content, in the order above.
- `## Breaking changes` gets one bullet per behaviour that breaks code written
  against the baseline: removed features, changed signatures, and minimum
  PHP/WordPress bumps. Each bullet names the old and the new behaviour.
- Keep `## Housekeeping` terse: one line per item, or a single collapsed line
  when it is all dependency bumps and CI edits.
- At most one short PHP code block, and only when prose cannot show the change
  (a new attribute, a changed resolution rule).
- Target roughly 250 words of prose. A reader must learn what breaks within 30
  seconds.

## 6. Check before printing

- Every claim traces to a commit, pull request or docs page you actually read.
  No invented version numbers, dates, links, contributor credits or advisory IDs.
- The `Since` line carries the tag `git describe --tags --abbrev=0 origin/main`
  returned, and the description mentions nothing that is already in that tag.
- The proposed version differs from the baseline in exactly one field, and that
  field is the highest signal the delta actually contains.
- The only `Version:` header in the repository belongs to `fastendpoints.php`,
  the end-to-end test plugin, and is not the library version: the baseline tag
  is. Never cite that header as the release version.

## 7. Output

Print the Markdown inside a fenced `markdown` block, with at most one line of
context before it and one line of caveats after it. Stop there: no
`gh release create`, no `gh release edit`, no tag, no push.
