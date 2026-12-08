# Vector storage: explicit migration and rollback

## Storage contract

`embedding` remains the authoritative legacy JSON rollback copy. `embedding_bin` contains the existing, **unmarked little-endian float32** format; no byte-format change or remigration is required. Binary cannot safely be inferred from content: `decode()` accepts only JSON/numeric arrays, `decode_binary()` is only for bytes known to originate in the binary column, and `decode_row()` implements binary-first with JSON fallback. All three retrieval consumers supply the query dimension. Numeric lists must be finite; encoding also rejects float32 overflow. A packed value starting with ASCII `[` is still binary.

This is validation, not a checksum: same-size finite corruption or text incorrectly written into a trusted binary column cannot always be detected. Dimension checks do not detect vectors from another model with the same dimensions. Unknown third-party callers that passed packed bytes to `decode()` must switch to the explicit API.

Text retrieval keeps the binary-only transfer path whenever every row already has a packed vector (measured 4.6 s → 0.37 s). Rows whose bytes fail validation are skipped rather than falling back, so no JSON is shipped on the fast path. JSON is still selected while any row is unmigrated, and it is the fallback for rows whose binary is invalid.

## Offline operator procedure

Do not invoke the tool from HTTP. Stop crawler/embedding writers, back up the database, and use a maintenance window. No automatic migration runs from retrieval or bootstrap. The compatibility method `ensure_binary_column()` is now a read-only column probe. Before this patch, its only repository caller was the explicit migration tool, not a runtime hook: the review identified an unsafe reusable DDL API rather than an observed new automatic binary migration hook. Existing text embedding/content_hash runtime schema upgrades predate this feature and are unchanged.

Run from the plugin checkout using the actual installation path:

```sh
php tools/vector-migrate.php --wp-load=/absolute/path/to/wp-load.php --stats
php tools/vector-migrate.php --wp-load=/absolute/path/to/wp-load.php --ensure
php tools/vector-migrate.php --wp-load=/absolute/path/to/wp-load.php --migrate
```

`--ensure` uses only `ALGORITHM=INSTANT`. Unsupported server versions, table engines/layouts, missing tables, and lock timeouts fail nonzero, with **no INPLACE/COPY fallback**. INSTANT still needs a metadata lock; the tool bounds session `lock_wait_timeout` to five seconds and restores it afterward. This is not a promise of zero locking. Have a DBA plan schema changes separately on servers without suitable instant ADD COLUMN support. DDL is not transactional across tables: earlier successful additions remain after a later failure, and rerunning skips them.

`--migrate` requires columns to exist and never writes the JSON column. Batches resume from NULL binary cells. Invalid JSON/failed updates remain unmigrated; no-progress and the per-table 200-batch cap return nonzero rather than falsely reporting completion. Fix invalid data before retrying. Existing non-NULL binary cells (including corrupt ones) are not repaired automatically. Progress counts population, not binary validity. Run offline to avoid a JSON/binary update race with embedding writers.

Rollback application code to JSON-only readers; retained JSON remains available. No DROP COLUMN or destructive rollback is needed. The tool does not deploy code or manage backups/maintenance mode.

## Local verification

```sh
php tests/reg_vector_codec.php
```

Covers packed roundtrip, JSON compatibility, truncated/malformed text, scalar/nested/nonfinite values, overflow, binary beginning with `[`, dimension mismatch, invalid binary fallback, and a no-DDL runtime probe. Unit tests do not establish real MySQL/MariaDB instant-DDL support or lock behavior; verify those only on a disposable integration database before operator-managed production migration.
