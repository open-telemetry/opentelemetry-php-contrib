### Fixed

- In a long-running worker (RoadRunner, FrankenPHP worker mode), a request with an unsampled `traceparent` no longer
  leaves its context attached after `terminate()`. The next request without a `traceparent` was its child and wasn't
  sampled, so after the first unsampled request the worker stopped tracing requests that didn't carry their own.
- With the `traceresponse` propagator configured, an unsampled request now gets a `traceresponse` header too, with
  the sampled flag `00`. It got none before.
