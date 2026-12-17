### Breaking changes

- Requires `open-telemetry/api` 1.14, for the general sanitization options.

### Added

- The `default` sanitizer follows `instrumentation/development.general.sanitization.url.sensitive_query_parameters`
  of declarative configuration. The list replaces the default list of redacted query parameters, and an empty list
  disables their redaction.
- `HttpConfig::fromConfigProperties()` returns the `HttpConfig` an instrumentation should use, with the general
  sanitization options applied. Use it in place of `$configuration->get(HttpConfig::class) ?? new HttpConfig()`.
- `Sanitization` and `UrlSanitization`, typed views of the general sanitization options, and
  `HttpConfig::withSanitization()` to apply them.
- `UrlSanitizationAware`, for sanitizers that follow the general URL sanitization options.

### Changed

- The `default` sanitizer also redacts the `AWSAccessKeyId` and `Signature` query parameters, which the URL semantic
  conventions list.
