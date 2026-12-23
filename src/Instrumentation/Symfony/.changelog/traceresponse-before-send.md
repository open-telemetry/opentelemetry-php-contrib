### Fixed

- The `traceresponse` header is now added when `handle()` returns for the main request. It was added in
  `terminate()`, which Symfony Runtime and `public/index.php` call after the response is sent, so clients never got it.
