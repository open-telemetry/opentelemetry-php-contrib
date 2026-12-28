### Fixed

- A 4xx or 5xx response gives the span an error status and sets `error.type` to the status code. Before, only a failed
  transfer did.
