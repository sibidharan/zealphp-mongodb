# Changelog

## [0.3.8] - 2026-12-25

### Fixed
- **A refused operation throws the official driver's exception, with the server's code and text.** Every server error used to be a plain `\Exception` with code 0 and a debug string, so `catch (BulkWriteException $e)` with `$e->getCode() === 11000` never matched, although it does with the official extension.

  | The server says | You catch (`MongoDB\Driver\Exception\…`) |
  |---|---|
  | a write failed: duplicate key (11000), validation (121), write concern | `BulkWriteException`, `getWriteResult()->getWriteErrors()` |
  | a command failed, including `findOneAnd*`, `find`, `aggregate`, `Database::command()` | `CommandException`, `getResultDocument()` is the server's reply |
  | `maxTimeMS` expired (50) | `ExecutionTimeoutException` |
  | no server, lost connection, bad login | `ConnectionTimeoutException`, `ConnectionException`, `AuthenticationException` |

  This works with and without the official extension loaded. The extension's own exception is `getPrevious()`.
- **An upsert that creates a document says so.** `getUpsertedCount()` was always 0 and `getUpsertedId()` always null after `updateOne()`, `updateMany()` and `replaceOne()`.
- **`bulkWrite()` counts upserts**, and has `getInsertedIds()` and `getUpsertedIds()` by operation index.
- **`bulkWrite()` obeys `ordered: false`.** It stopped at the first failed operation and never ran the rest. Now the rest runs, then `BulkWriteException` is thrown with the counts and every failed index.
- **`findOneAndReplace()` no longer hides the server's error** behind "Custom user error".

### Upgrading
- **Upgrade the extension and the Composer package together.** Either half alone keeps working as before; with the old library the plain exception does have the server's code.
- Code that treats every database error alike because no class ever matched will now reach its specific `catch`. These exceptions are `\RuntimeException`s, so `catch (\RuntimeException $e)` around a database call catches them too.
- The message is the server's own. Text that only the debug string had, such as the name `NamespaceNotFound`, is no longer in it: compare the code.
- `bulkWrite()` still sends one request per operation.
- With the official extension **2.x** loaded, PHP code cannot fill in `BulkWriteException::getWriteResult()`; calling it there is an error. Class, code and message are right. With 1.x, or without that extension, it works.
- Not changed: `createIndex()` still returns `"_existing"` on a conflict (#55); sessions, change streams, GridFS and the raw `*_async` functions raise what they raised.


## [0.3.7] - 2026-12-25

### Fixed
- **Operation options are no longer dropped** (#7, #15, #47, #49). Every option below was accepted and then ignored, so a call returned a wrong answer instead of an error. `findOneAndUpdate()` / `findOneAndReplace()` / `findOneAndDelete()` with a `sort` took whichever document came first, so a queue could hand out the wrong item. Now forwarded:

  | Operation | Options |
  |---|---|
  | `find`, `findOne` | `collation`, `hint`, `maxTimeMS`, `let`, `comment`, `min`, `max`, `returnKey`, `showRecordId`, `allowPartialResults`; `allowDiskUse`, `batchSize`, `noCursorTimeout` on `find`; `skip` on `findOne` |
  | `findOneAndUpdate` | `sort`, `arrayFilters`, `collation`, `hint`, `maxTimeMS`, `let`, `comment` |
  | `findOneAndReplace`, `findOneAndDelete` | `sort`, `projection`, `collation`, `hint`, `maxTimeMS`, `let`, `comment` |
  | `updateOne`, `updateMany` | `arrayFilters`, `collation`, `hint`, `let`, `comment` |
  | `replaceOne`, `deleteOne`, `deleteMany` | `collation`, `hint`, `let`, `comment` |
  | `countDocuments` | `limit`, `skip`, `collation`, `hint`, `maxTimeMS`, `comment` |
  | `distinct` | `collation`, `maxTimeMS`, `comment` |
  | `aggregate` | `allowDiskUse`, `batchSize`, `bypassDocumentValidation`, `collation`, `hint`, `maxTimeMS`, `let`, `comment` |

- A newly forwarded option with a value of the wrong type is an error that names it. `null` means "not given".

### Upgrading
- **Upgrade the extension and the Composer package together.** The PHP library before 0.3.0 throws the options of `insertOne`, `deleteOne`, `deleteMany`, `countDocuments`, `distinct` and `findOneAndDelete` away before the extension sees them; a new extension alone changes nothing for those calls.
- `maxTimeMS` is enforced now: a query that runs longer than the limit your code gives fails, as it does with the official driver.
- The raw extension function `zealphp_mongodb_aggregate_cursor_async()` takes no options argument and is unchanged.


## [0.3.6] - 2026-12-25

### Fixed
- **`createIndex()` / `createIndexes()` no longer drop index options** (#16, #57). Only `name`, `unique`, `sparse`, `background` and `expireAfterSeconds` reached the server; everything else was discarded without an error. The harmful case is a **partial unique index**: without its `partialFilterExpression` it is a plain unique index, so two documents that both lack the field collide with E11000. Now forwarded: `partialFilterExpression`, `collation`, `hidden`, `weights`, `default_language`, `language_override`, `textIndexVersion`, `2dsphereIndexVersion`, `bits`, `min`, `max`, `wildcardProjection`, `storageEngine`. A malformed `collation` is an error.
- **`listIndexes()` returns the server's own index documents** (#17) instead of `key`/`name`/`unique`/`sparse` only, so `isTtl()`, `getVersion()` and `$index['partialFilterExpression']` are right.
- **`listIndexes()` on a collection that does not exist returns `[]`**, like the official driver, instead of throwing NamespaceNotFound (code 26).

### Upgrading
- An index built by an earlier version **stays as it was built**. Compare `listIndexes()` with what your code asks for; drop and recreate the ones whose options were lost. Asking again for the same name with the right options does not repair it: the server reports a conflict and `createIndex()` still returns `"_existing"` (#55).
- The native extension version now matches the release again (#71): 0.3.4 and 0.3.5 shipped an extension that reported 0.3.3.


## [0.3.5] - 2026-06-10

### Added
- **One-command reproducible parity rig** — `docker compose -f parity/docker-compose.yml up --build --abort-on-container-exit parity` builds BOTH stacks from scratch in one image (pecl ext-mongodb + Apache for the C path; rustup/cargo-built `zealphp_mongodb.so`, `pie install zealphp/ext`, Packagist `zealphp/zealphp` for the Rust path), boots a single-node MongoDB replica set (auto-initiated via compose healthcheck), and deep-diffs all 11 op groups. **Exit code 0 = byte-identical** (CI-friendly); `SOAK=1` adds the RSS-bounded memory soaks. Verified end-to-end from a pristine checkout: 11/11 identical, FULL PARITY, exit 0.


## [0.3.4] - 2026-06-10

### Fixed
- **Drop-in contract: `prepareBSON()` now accepts official-namespace `MongoDB\BSON\*` value objects** (Binary, Decimal128, Timestamp, Javascript, MinKey, MaxKey, Int64) — found by the new parity rig: user code written for the official library passes these (the drop-in promise), but they fell into the generic object branch and crashed on private props (`"\0"` keys). Mapped explicitly via getters to canonical extended JSON v2 (the polyfill's and C ext's `jsonSerialize()` speak the legacy v1 dialect the Rust parser does not accept). Generic plain objects now serialize via `get_object_vars()` (public props) instead of an `(array)` cast.

### Added
- **`parity/` — dual-runtime parity + memory rig**: the same service code served by Apache + mod_php + pecl ext-mongodb (C) and by ZealPHP + OpenSwoole + zealphp_mongodb (Rust), against one replica set; results canonicalized and deep-diffed. **11/11 op groups byte-identical** — CRUD, queries, aggregation, full BSON type matrix, indexes, bulk, transactions (commit + abort visibility), change streams (pipelines + resume tokens), GridFS (multi-chunk + revisions). Plus `scripts/soak.sh` RSS-bounded memory soak for both paths.


## [0.3.3] - 2026-06-10

### Fixed
- **Unbounded memory growth in `Bucket::openUploadStream()`** — the upload-stream wrapper kept a `resource id → file id` static map that was never evicted: one orphan entry per upload, forever, on long-running workers (the classic ext-mongodb-area growth pattern). The id now rides a per-stream token (the wrapper path) and is **evicted in `stream_close()`**, which PHP invokes on `fclose()` AND on resource GC — bounded even for abandoned streams. (A stream-context design doesn't work: the fopen context is not readable from outside via the stream handle.)
- Memory soak pinned: 3,000 iterations of session create/end (explicit + destructor-abandoned), change-stream open/close (destructor-only), and GridFS upload-stream/download/delete — **RSS flat at +0.0 MB after warmup**; Rust session/stream registries confirmed destructor-evicted.


## [0.3.2] - 2026-06-10

### Added — genuine C-driver parity for the three stubbed areas
- **Real multi-document transactions.** `Client::startSession()` now creates a server-backed `ClientSession` in the Rust driver (session registry, same pattern as cursors). New ext functions `zealphp_mongodb_session_start/_start_transaction/_commit_transaction/_abort_transaction/_end/_lsid/_cluster_time/_operation_time`. Every Collection op accepts `['session' => $session]` (threaded as the internal `__session` registry id) and rides the same server transaction — including reads, which see the transaction snapshot. Session-scoped `find()`/`aggregate()` collect eagerly (driver `SessionCursor` borrow rule) and return an `ArrayCursor`. Replica set required (server rule). Pinned by `tests/Integration/TransactionTest.php` (7 cases: commit-visible, abort-invisible, read-your-own-uncommitted-writes, snapshot isolation, real lsid, operationTime, ended-session guard).
- **Real change streams.** `Collection::watch()`, `Database::watch()`, `Client::watch()` open a server change stream (`zealphp_mongodb_watch` + `change_stream_next/_resume_token/_is_alive/_close`). `ChangeStream` is a real `Iterator` with mongo-php-library semantics — `next()` blocks up to `maxAwaitTimeMS`, `key()` counts delivered events, `getResumeToken()` returns the live token; pipelines and `fullDocument: updateLookup` supported. Replica set required. Pinned by `tests/Integration/ChangeStreamTest.php` (6 cases incl. pipeline filtering and db-scoped watch).
- **Real GridFS.** `Database::selectGridFSBucket()` returns a working `Bucket`: `uploadFromStream`, `openUploadStream` (write-through stream wrapper, uploads on `fclose()`, file id known before close), `downloadToStream[ByName]`, `openDownloadStream[ByName]` with revisions, `delete`, `deleteByName`, `rename`, `drop`, `find`/`findOne`, files/chunks collection accessors. Driver-side chunking. Pinned by `tests/Integration/GridFSTest.php` (6 cases incl. a 600 KiB multi-chunk round-trip and binary-safety).

### Changed
- `Collection::find()`/`aggregate()` return type widened to `Cursor|ArrayCursor` (ArrayCursor only when a session is passed).
- `Session` unit stubs replaced by integration coverage; constructing `Session`/`ChangeStream`/`Bucket` without the matching ext functions fails fast with a versioned message.

[Unreleased → 0.3.1 notes below]


## [0.3.1] - 2026-06-10

### Fixed
- **BSON polyfill link-compatibility with `mongodb/mongodb` 1.x** — the polyfill's `MongoDB\BSON\Serializable`/`Unserializable` interface methods declared typed returns; the 1.x library implements them untyped (`#[ReturnTypeWillChange]`), making every Model class a worker-killing `E_COMPILE_ERROR` on first autoload — i.e. on the **first query returning a real document** (root cause of ext-zealphp#36, the wgvpn "password_verify hang"). Interface methods are now untyped; both 1.x (untyped) and 2.x (typed) implementations link. Pinned by `PolyfillLinkCompatTest`.

### Changed
- **Session transactions and `Client::watch()` now FAIL LOUD** — `startTransaction`/`commitTransaction`/`abortTransaction` previously flipped a local state string while every operation ran **non-transactionally** (fake ACID); `watch()` returned an empty `ChangeStream` that never delivered events. All four now throw `Exception\RuntimeException('… not yet supported …')` like GridFS, until the real implementations land in v0.4.0. If your code calls these, it was silently broken before — now it tells you.


## [0.1.1] - 2026-05-19

### Added
- **Async streaming cursor with batch fetching** (`AsyncCursor` class) — streams documents from MongoDB cursors in coroutine mode with eager batch loading. Small result sets complete in a single async round-trip; large result sets stream in batches of 100. Dedicated Rust functions `zealphp_mongodb_find_cursor_async` and `zealphp_mongodb_aggregate_cursor_async`.
- **BSON type parity with official driver** — `wrapDoc()` now returns proper `BSONDocument` and `BSONArray` objects instead of plain PHP arrays, matching the `mongodb/mongodb` library's type contract.

### Changed
- **Direct BSON-to-PHP conversion** — Eliminated the JSON serialization round-trip in the async path. BSON `Document`s are now stored directly in a `BatchResult` store (`Vec<Document>`) and converted to native PHP arrays via `bson_convert::doc_to_php()` on the PHP thread.
- **waitEvent-based coroutine bridge** — Replaced `Channel` + `Event::add` with the simpler `Coroutine\System::waitEvent()` pattern in `AsyncBridge::exec()` and `Collection::awaitBatch()`, eliminating closure and Channel allocation overhead.

### Fixed
- Widened `mongodb/mongodb` version constraint to `^1.15 || ^2.0` for broader compatibility.
- CI improvements: Psalm stub files for `BSONDocument`/`BSONArray`, coding standards fixes.

## [0.1.0] - 2025-05-17

Initial release with synchronous and async MongoDB operations, connection pooling, CRUD operations, aggregation pipeline, index management, and OpenSwoole coroutine integration.
