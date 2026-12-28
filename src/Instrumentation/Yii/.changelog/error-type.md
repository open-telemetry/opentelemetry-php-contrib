### Breaking changes

- A 4xx response no longer gives the server span an error status, and neither does an `HttpException` with a 4xx status
  code, such as the one for an unknown page. The semantic conventions leave it unset for server spans, because the
  client made the mistake. Update alerts that count these spans, or use `http.response.status_code`.

### Fixed

- Spans with an error status set `error.type`, to the status code of a 5xx response or the class of the exception.
- The server span of an `HttpException` sets `http.response.status_code` to the exception's status code.
