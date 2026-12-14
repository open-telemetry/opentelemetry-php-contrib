### Fixed

- Spans for writes the server rejects, such as an insert with a duplicate key, now have an error status. The driver
  reports these errors in the reply of a command that otherwise succeeded, so the spans used to look successful while
  the application received a `BulkWriteException`.
