### Breaking changes

- `explain` spans now record the collection of the command they explain, so they are named
  `MongoDB <collection>.explain` and carry `db.collection.name`, instead of `MongoDB explain` with no collection.
  Update queries and dashboards that match the old span name.
