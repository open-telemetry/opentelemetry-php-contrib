### Fixed

- `http.request.body.size` and `http.response.body.size` are recorded as integers, as the semantic conventions define
  them, not as strings. They are left out, not set to an empty string, when there is no `Content-Length` header.
