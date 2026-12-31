### Fixed

- The `traceresponse` header is now added when `handle()` returns for the main request. It was added in
  `terminate()`, which Symfony Runtime and `public/index.php` call after the response is sent, so clients never got it.
  A response marked for a shared cache or CDN to store gets none. `HttpCache` with a `default_ttl` makes responses
  public after `handle()` returns: see the README. A `Server-Timing` value replaces only a metric with the same name,
  not the ones the application set.
