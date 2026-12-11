# Changelog

Notable changes to `open-telemetry/opentelemetry-auto-mongodb`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 0.5.0 - 2026-12-09

### Breaking changes

- `getMore` spans now record the collection, so they are named `MongoDB <collection>.getMore` and carry
  `db.collection.name` like the query that opened the cursor, instead of `MongoDB getMore` with no collection.
  Update queries and dashboards that match the old span name ([#778]).
- `explain` spans now record the collection of the command they explain, so they are named
  `MongoDB <collection>.explain` and carry `db.collection.name`, instead of `MongoDB explain` with no collection.
  Update queries and dashboards that match the old span name ([#787]).

## 0.4.1 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-auto-mongodb/releases).

[#778]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/778
[#787]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/787
