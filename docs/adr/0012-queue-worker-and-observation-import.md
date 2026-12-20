# 0012. Queue worker and observation import

* Status: Proposed. Implemented in M3 task 4, and waiting for the project owner's review.
* Date: 2026-12-18

## Context

[ADR 0011](0011-metadata-synchronization-and-import-planning.md) left the platform
with an `ImportPlan`: the entities exist, their IDs are known, and one
`DataRequest` is ready for each indicator. Nothing fetched or stored an
observation yet. M3 task 4 had to run such a plan, in the background, without an
`ImportRun` entity and without changing the database.

Five facts from the existing code and from the live API shaped the answer.

1. **Drupal keeps an item that throws.** `QueueProcessTrait::processItem()`
   deletes an item when the worker returns, and on any other exception it only
   logs and **leaves the item in the queue**. A worker that throws on a permanent
   failure therefore retries it for ever. `DelayedRequeueException` holds an item
   back, and `SuspendQueueException` releases it and skips the queue.
2. **A queue cannot carry a counter.** `DelayedRequeueException` re-queues the
   *same* item, so an attempt count cannot be written into it. Without somewhere
   to keep that count, "retry at most n times" cannot be honoured.
3. **The source fails in two shapes.** Measured on 2026-12-18: the data service
   first hung with no bytes for 150 and 240 seconds, then answered HTTP 502 in
   under a second with a WAF page, for about six minutes, while the metadata
   service answered normally. It then recovered by itself, and ordinary requests
   took 15 to 39 seconds. **No `Retry-After` header was sent, 502s included.**
4. **The answer names areas by a code the entity does not hold.** Every
   observation row carries the 2-letter code, and the five income groups carry no
   3-letter code at all. Only the plan's metadata description joins `XD` to the
   stored `HIC`.
5. **There are no foreign keys.** `upsertMultiple()` does not check that an area
   or indicator ID exists, by design, so a stale ID becomes an observation that
   points at nothing.

## Decision

**One queue item per request, carrying the whole plan.**

```
plan (N requests) ──► N queue items ──► worker ──► fetch ──► normalizeWithMetadata
                                                     │                │
                                            look IDs up again ◄───────┘
                                                     │
                                            upsertMultiple()
```

| Part | Lives in | Job |
|------|----------|-----|
| `Queue\ImportTask` | `oda_import` | The payload: the plan, which request it runs, the attempt, when it may run, the version. |
| `Queue\TaskCodec` | `oda_import` | Writes and reads that payload, with a closed list of classes. |
| `Queue\ImportQueue` | `oda_import` | Puts an approved plan in the queue, one item per request, and queues later attempts. |
| `Queue\RetryPolicy` | `oda_import` | How often and how long to wait. |
| `Run\ObservationImporter` | `oda_import` | Runs one request: fetch, place, write. The only code that writes observations. |
| `Plugin\QueueWorker\ObservationImportWorker` | `oda_import` | Turns an outcome into what the queue should do. |

**Why one item per request.** It is what makes a half-finished plan safe without a
record of a run. The queue *is* the record: a request that is done is gone from
it, and one that failed is in it as a later attempt. A failure therefore cannot
lose what another request already stored, and a retry fetches only what failed.
The cost is that the plan is repeated in each item. Measured: a plan covering
every World Bank area (296 of them) and one indicator makes a payload of
**166,175 bytes**, and a plan with n indicators costs that much n times. It is
accepted, because it is bounded by the number of indicators and it keeps each item
able to run on its own, but it is the figure to watch if a plan ever covers many
indicators at once.

**No new provider interface.** Fetching is `DataProviderInterface::fetch()`, which
already exists, and placing the rows is `normalizeWithMetadata()` from the
capability of ADR 0011. The worker names no provider and reads no payload.

**Serialization: PHP, with a closed list of classes.** The item holds **text**, so
Drupal's own queue only ever serializes a string, and the thirteen classes a task
may contain are listed in `TaskCodec::ALLOWED_CLASSES`. A payload that names
anything else does not come back as that class. A test reads the payload itself
and fails if a task ever holds a class the list does not have.

A data-only encoding (arrays and JSON) was considered, as it needs no list at
all. It was not taken: it would need an encoder and a decoder for thirteen value
objects, and each is a place where a field can be dropped unnoticed. The plan's
own `toArray()` already shows how that goes wrong — it omits the metadata
description, without which the income groups cannot be placed at all.

**Versioning.** `ImportTask::VERSION` is checked before anything runs. A version
this release does not know, a payload that is not a task, one that is damaged, or
one that asks for a request the plan has not, is **reported and dropped**. None
of them is ever read as "a plan with nothing in it".

**The queue lifecycle, in full.**

| What happened | The worker | The queue |
|---------------|------------|-----------|
| Stored, wholly or in part | returns | deletes the item |
| The source had nothing | returns | deletes the item |
| A fault that may pass, attempts left | queues the next attempt, returns | deletes this item; the successor holds the work |
| A fault that may pass, no attempts left | logs an error, returns | deletes the item |
| A fault that will not pass | logs an error, returns | deletes the item |
| The item cannot be read | logs an error, returns | deletes the item |
| Not due yet | throws `DelayedRequeueException` | holds it back, and no attempt is used |

The worker never lets an exception out for a failure of the source. That is
deliberate, and it is the reason the retry is arranged here rather than left to
Drupal: an item that throws is kept and run again without end.

**The retry policy.** Four attempts in all; the wait doubles from 60 seconds and
is capped at an hour; half of each wait is fixed and half is random, so items that
failed together do not all return in the same second. The numbers are arguments of
`oda_import.retry_policy` in `oda_import.services.yml`, which is where a site
changes them. Retried: HTTP 429 and every 5xx (502, 503 and 504 included), a
connection or read timeout, a transfer that broke, and a write that the database
refused. Not retried: an unknown provider, a provider that cannot place rows, an
invalid request, an answer that cannot be used (an API error sent with HTTP 200
among them), a row the storage refuses, and an unreadable item.

`Retry-After` is honoured if a provider ever reports one — `RetryPolicy::delayAfter()`
takes it and uses it as it is, within the cap. **None does today**: the World Bank
sends no such header, and the neutral `TransportException` has no field to carry
one. Adding one would change an `oda_core` exception, which was not done here.

**Entity IDs are looked up again, in bulk, immediately before writing.** The plan's
IDs were true when it was made. With no foreign keys, writing a stale one would
create an observation pointing at nothing, so the importer re-maps the batch's
distinct codes (one query for the areas and one for the indicators, whatever the
number of rows) and writes the fresh IDs. A row whose code no longer resolves is
counted and named in the outcome, and the rest are still stored.

**Writing goes through `ObservationStorage::upsertMultiple()` unchanged**, with its
validation, its single transaction, its chunking and its cache invalidation. So an
import of the same answer twice stores the same thing and changes nothing. A row
the storage refuses rolls the whole batch back, and that is reported as permanent:
the same answer would come back.

**Nothing is written until every page is fetched.** A request that fails half way
is retried whole. That costs a fetch and keeps the write in one piece. At most 50
pages are read for one request.

## Consequences

* An import can run under cron with no further code: the worker's `cron` time is
  300 seconds, long enough for a source measured at 15 to 39 seconds a request and
  for several pages. **Nothing enqueues a plan automatically** — a scheduler is
  still to come, so an import starts only when something calls
  `ImportQueue::enqueue()`.
* A plan is not stored anywhere but in its queue items. When this was written, a
  plan whose items were all done left no trace beyond the log. **That is no longer
  so: [ADR 0013](0013-import-runs-and-request-records.md) added the record of a
  run and of each of its requests.**
* **A partly finished plan** is now visible as a run that is still `running`, with
  the requests that have reported. There is still no page that shows it. The log
  line of each task carries the counts.
* The same plan queued twice runs twice. Nothing stops that, and nothing breaks:
  the write is repeatable. A scheduler will need a lock.
* An item holds its plan, so a plan that covers every area makes a large payload
  (162 KB measured, per indicator). It is bounded, and it is the price of each item
  standing alone. A plan over many indicators and every area would be worth
  measuring again before it is queued.
* A queue worker is a plugin and can be serialized, so its injected services are
  held in `protected` properties, not `private` ones. PHPStan catches that.
* `oda_import` may now use a queue and write observations. The scope guard was
  re-aimed rather than relaxed: each of those is allowed in one named file and
  forbidden everywhere else, and cron, batches and provider names stay forbidden
  outright.

**Still out of scope when this was written:** cron scheduling, an `ImportRun`
entity (added in ADR 0013), a status page, console commands, new fields or entity
types, database changes, and anything about Charts.
