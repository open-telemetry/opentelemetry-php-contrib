### Fixed

- Spans for relations loaded with `with()` now appear under the `get` span that loaded them, instead of next to it,
  so the `get` span's duration now includes the time spent loading those relations. The `get` span's
  `code.function.name` has changed from `...::getModels` to `Illuminate\Database\Eloquent\Builder::get`, so please
  update any queries that filter on it.
