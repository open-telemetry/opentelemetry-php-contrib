# Maintaining packages

Each package here needs someone to keep it working with new PHP versions, new releases of the library it supports,
and new releases of the OpenTelemetry SDK. When a package no longer has that, it is deprecated, then removed. Users
get notice before it stops working, not after.

## When to deprecate a package

A maintainer may propose deprecating a package when one of these is true:

- The library, extension or service it supports has reached end of life, or its project is archived.
- Something else replaces it, such as a feature of the SDK, another package in this repository, or instrumentation
  that the library ships itself.
- It has no component owner in [.github/component_owners.yml](.github/component_owners.yml), and for 30 days its CI
  has failed or it has not supported a new PHP or SDK release, with nobody working on a fix.
- Another reason, which the proposal explains. The maintainers decide on it as on any other.

Low download numbers are not a reason on their own, as a new package starts with few. They can support a proposal
made for one of the reasons above. Wide use does not exempt a package that meets one of them.

## Propose a deprecation

This repository has issues turned off, so open the issue in opentelemetry-php, with the
[deprecation form](https://github.com/open-telemetry/opentelemetry-php/issues/new?template=deprecation.yml). It titles
the issue `[opentelemetry-php-contrib] Deprecate`, for you to add the package name, and adds the `deprecation` label.
It asks for:

- the reason, from the list above, with links that support it
- what users should use instead, or that there is no replacement
- the earliest removal date, at least three months after the deprecation is released

Raise it at the next SIG meeting. The issue stays open for comment for at least 14 days, then the maintainers decide.

Nobody has to watch the dates. A workflow in opentelemetry-php comments on the issue when the 14 days are over, and
again on the earliest removal date. If the deprecation is released later than planned, edit the date in the issue,
and the reminder moves with it.

If the package has no owner, it can be saved. Someone volunteers to own it, adds themselves to
`.github/component_owners.yml` and fixes the problem. The maintainers then close the proposal.

## Mark the package deprecated

In one pull request:

- Add a notice to the package's `README.md`, under its title and badges:

  ```markdown
  > [!WARNING]
  > This package is deprecated, and will be removed after 2027-06-30. Use `open-telemetry/replacement` instead.
  > See open-telemetry/opentelemetry-php#123.
  ```

  The package's own repository publishes this README, so refer to the issue by its full name, not `#123`.

- Add `@deprecated` to the docblock of each class that users call directly, with the same advice.
- Add a [changelog fragment](CONTRIBUTING.md#changelog) with a `### Deprecated` entry that says what to use instead.

Then release the package, so the notice reaches Packagist. Also add `deprecated: {reason: ...}` to the package's entry
in the [OpenTelemetry registry](https://github.com/open-telemetry/opentelemetry.io/tree/main/data/registry).

A deprecated package gets security fixes and fixes for serious bugs. It gets no new features, and no support for new
versions of the library it supports.

Don't set `abandoned` in the package's `composer.json` yet. Packagist marks the package abandoned when the split
pushes that change. From then on, `composer audit` fails for every project that installs the package, and that
includes the months of notice.

## Remove the package

Remove the package on or after the date in the issue, and at least one release after the deprecation.

1. Set `abandoned` in the package's `composer.json` to the replacement's package name, or to `true` if there is none.
   Change the `README.md` notice to say the package is no longer maintained. Merge this on its own. The split pushes
   it to the package's repository, and Packagist marks the package abandoned. Check the package page shows that
   before going on. Removing the key later does not undo this. A maintainer has to un-abandon it on Packagist.
2. In a second pull request:
   - Delete the package's directory.
   - Remove it from `.gitsplit.yml`, from the root `composer.json` if it is listed there, and from
     `.github/component_owners.yml`.
   - Run `make ci-generate`. It deletes the package's workflow and its entry in the root `README.md`.
   - Search the repository for the package's name and path, and remove what is left.
3. After that merges, a maintainer:
   - archives the package's repository in the `opentelemetry-php` organization
   - removes the package's entry from the OpenTelemetry registry, as its link to the source now fails
   - closes the package's open issues and pull requests, with a link to the deprecation issue
   - closes the deprecation issue

Released versions stay installable from Packagist, with a warning that the package is abandoned. Projects that still
need the package can pin its last release, or fork its repository.

A removed package can come back as a new package, if someone will own it. A maintainer unarchives its repository and
un-abandons it on Packagist.

Code under `src/` that is not in `.gitsplit.yml` is not published, so nobody installs it. It can be removed in an
ordinary pull request.
