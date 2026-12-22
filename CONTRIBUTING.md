### Changelog

Each package under `src/` has a `CHANGELOG.md`, but pull requests don't edit it. If your change affects a package's
users, add a changelog fragment to the package's `.changelog/` directory instead. Give it a short name that describes
your change, such as `src/Instrumentation/Laravel/.changelog/route-span-name.md`. Don't worry much about the name, as
the next release deletes the file. The fragment holds your entries as they would appear under `Unreleased`:

```markdown
### Fixed

- The server span is named after the route, not the URI.
```

Use the `Breaking changes`, `Added`, `Changed`, `Deprecated`, `Removed`, `Fixed` or `Security` heading, each with
at least one `- ` entry. Don't link to your pull request, as the release adds the link. Say what changed for the user
and what they need to do, if anything. Put anything that can break existing code or configuration under
`Breaking changes`, including a raised PHP or dependency minimum.

A change that touches several packages gets a fragment in each one it affects. Tests, CI, tooling and internal
refactoring don't need one.

The headings decide the next release. `Fixed` or `Security` alone make a patch release. Any other heading makes a
minor release. The release moves each package's fragments into its `CHANGELOG.md` and deletes them.

A check flags a pull request that changes a package's `.php` files or `composer.json` without a fragment, or that
adds an entry to `CHANGELOG.md` instead of a fragment. Changes under `tests/` or `examples/`, and to the per-project
tool configs, don't need a fragment. If no fragment is needed, or a `CHANGELOG.md` edit is deliberate, such as fixing
a typo, a maintainer adds the `skip-changelog` label. To run the check locally, use `make changelog`. The rules are in
the [dev-tools README](https://github.com/opentelemetry-php/dev-tools#write-a-changelog-fragment).

### Deprecating a package

To propose deprecating a package, or to take over one that is being deprecated, see [MAINTENANCE.md](MAINTENANCE.md).

### Maintainers

- [Bob Strecansky](https://github.com/bobstrecansky), Intuit
- [Brett McBride](https://github.com/brettmc), Deakin University

For more information about the maintainer role, see the [community repository](https://github.com/open-telemetry/community/blob/main/guides/contributor/membership.md#maintainer).

### Approvers

- [Ago Allikmaa](https://github.com/agoallikmaa)
- [Cedriz Ziel](https://github.com/cedricziel)
- [Chris Lightfoot-Wild](https://github.com/ChrisLightfootWild)

For more information about the approver role, see the [community repository](https://github.com/open-telemetry/community/blob/main/guides/contributor/membership.md#approver).

### Triagers


For more information about the triager role, see the [community repository](https://github.com/open-telemetry/community/blob/main/guides/contributor/membership.md#triager).

Find more information about the triager role in the [community repository](https://github.com/open-telemetry/community/blob/master/community-membership.md#triager)
