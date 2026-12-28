### Added

- The server span sets `url.path`, `server.address`, `server.port` and `client.address`. The client address comes from
  `getUserIP()`, which uses the request's trusted hosts.
