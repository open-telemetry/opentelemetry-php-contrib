### Fixed

- Spans for writes the server rejects, such as an insert with a duplicate key, now have an error status, with the
  number of rejected writes as its description and the server's error code in `db.response.status_code` and
  `error.type`. The driver reports these errors in the reply of a command that otherwise succeeded, so the spans used
  to look successful while the application received a `BulkWriteException`.
