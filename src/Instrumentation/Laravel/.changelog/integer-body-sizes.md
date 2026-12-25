### Fixed

- `http.request.body.size`, `http.response.body.size` and `client.port` are recorded as integers, as the semantic
  conventions define them, not as strings. A body size is left out when there is no `Content-Length` header.
