### Fixed

- `http.request.body.size` and `http.response.body.size` are recorded as integers, as the semantic conventions define
  them. They were strings when they came from the `Content-Length` header.
