### Fixed

- `http.request.body.size` is recorded as an integer, as the semantic conventions define it, not as a string. It is left
  out, not set to an empty string, when there is no `Content-Length` header.
