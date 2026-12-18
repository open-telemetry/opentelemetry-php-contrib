### Fixed

- A scope the application leaves attached on top of the request's, made from the request's context (for example a
  span activated in a `kernel.request` listener and never detached), no longer keeps the request's scope attached.
  With a leaked span the request span wasn't ended either. Either way, the next request without a `traceparent`
  joined the previous request's trace. Sub-requests are covered too.
