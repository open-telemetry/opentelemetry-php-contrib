### Fixed

- A scope the application leaves attached during a request (for example a span activated in a `kernel.request`
  listener and never detached) no longer keeps the request's scope attached. The request span wasn't ended, and the
  next request without a `traceparent` became a child of the leaked span. Sub-requests are covered too.
