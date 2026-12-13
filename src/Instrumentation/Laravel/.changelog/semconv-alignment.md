### Breaking changes

- Every instrumentation scope reports schema URL 1.45.0. Most reported 1.24.0, and the HTTP client, query and
  Redis scopes reported none.
- `http.request.method` is `_OTHER` for a method the HTTP conventions do not list, on server and client spans. The
  method as sent is in `http.request.method_original`, and the span name starts with `HTTP` instead of the method.
- `network.protocol.version` on HTTP server spans is the version alone, such as `1.1`, before the response is
  known. It was `HTTP/1.1`.
- `db.namespace` on Redis spans is a string, as the conventions define it. It was an integer.
- `server.port` on query spans is an integer when the connection configures the port as a string.

### Added

- `error.type` on spans that end with an exception, on HTTP server spans for a 5xx response, and on HTTP client
  spans for a 4xx or 5xx response or a failed connection.
- `messaging.operation.name` and `messaging.operation.type` on queue spans.
- `messaging.destination.name` on spans for the `database` queue.
- `messaging.system.name` and `messaging.destination.name` on the span for `Queue::later()`.
- `network.peer.port` on HTTP server spans.
- `server.port` on Redis spans.

### Fixed

- The span for `Queue::bulk()` reports the queue it was given in `messaging.destination.name`, not the default
  queue.
