### Added

- HttpClient spans set `server.address` and `server.port` from the request URL. The port is 80 or 443 when the URL has
  none.
- HttpClient spans set `network.protocol.version` to the HTTP version of the response, such as `1.1` or `2`.
