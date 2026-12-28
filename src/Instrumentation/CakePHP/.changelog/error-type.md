### Breaking changes

- An exception that CakePHP turns into a 4xx response or a redirect, such as `NotFoundException`, no longer gives the
  span an error status. The semantic conventions leave it unset for server spans, because the client made the mistake.
  Update alerts that count these spans, or use `http.response.status_code`.

### Fixed

- Spans with an error status set `error.type`, to the status code of a 5xx response or the class of the exception.
- When a controller throws, `http.response.status_code` is the status code of the HTTP exception, and is left out for
  any other exception. It was the status code of the unfinished response before, usually 200.
