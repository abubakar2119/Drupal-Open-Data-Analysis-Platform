# 0013. Import runs and the record of each request

* Status: Proposed. Implemented after M3 task 4, with the owner's approval of the design (the second table, "option B"). It waits for the owner's review.
* Date: 2026-12-19

## Context

[ADR 0012](0012-queue-worker-and-observation-import.md) made a plan run from a
queue, one item for each request, and left the queue as the only record of how far
an import had got. That left four things the owner wanted and the queue cannot
say: when an import started and ended, what it wrote, whether it succeeded in
part, and whether the same work is already being imported.

Four facts decided the shape of the answer.

1. **Drupal's queue delivers at least once.** A worker that dies after it did its
   work and before the queue deletes the item does not lose the item: the lease
   runs out and the item is handed out again. So a counter that is added to as
   requests finish counts a request twice after a crash, and "the run finished"
   can be decided too early.
2. **Workers run side by side.** Two processes finish requests of one run at the
   same moment. Reading a run, working out its new numbers and saving it loses
   one of their answers.
3. **A statement run directly does not translate its errors.** Only Drupal's
   query builders turn a driver's constraint error into
   `IntegrityConstraintViolationException`. A prepared statement that is run by
   hand rethrows the raw `PDOException`, and entity `save()` wraps it in an
   `EntityStorageException`. Neither is caught by the class one would expect. (Both
   were found by tests, and both are fixed.)
4. **Drupal creates the queue's table on first use**, with a `CREATE TABLE`.

## Decision

**A run is an entity, and what became of each request is a table.**

| Part | What it is |
|------|------------|
| `oda_import_run` (entity `ImportRun`, in `oda_import`) | One row for each import: provider, status, when it started, moved and finished, a readable scope, the number of requests, and counters. It holds **no copy of the plan**: each queue item carries the plan, because placing a row needs it. |
| `oda_import_run_request` (a plain table) | One row for each request that has *ended*: its status, the attempt that ended it, when, how many rows it wrote and left unplaced, and its last error. Unique on `(run_id, request_index)`. |

The record is a plain table and not an entity on purpose. Nothing lists it, edits
it or renders it. What it must do is accept one row for a request and refuse a
second, in one statement, from several processes at once. A unique key does that;
an entity save does not.

**A request is recorded once, by the database.** The record is written by one
statement that selects from the run row:

```sql
INSERT INTO oda_import_run_request (...)
SELECT ... FROM oda_import_run r
 WHERE r.id = :run AND r.finished IS NULL AND :index < r.requests_total
```

* The unique key on `(run_id, request_index)` refuses a second record of the same
  request. That is the queue item that came back after a crash.
* `finished IS NULL` writes nothing for a run that has closed. A closed run cannot
  be changed by a late request.
* `:index < requests_total` writes nothing for a request number the run does not
  have, so a damaged item cannot make a run look finished early.
* When the key refuses a record, the code does not trust the error to mean "a
  duplicate": the same family of errors covers any constraint. It asks the
  database whether the request is recorded, and passes the error on if it is not.

**The status is read from the records, never counted up.** When the last record is
in, the run's status is worked out from them, and the counters on the run row are
written once, as the run closes. Two workers that both see the last record work
out the same status from the same rows, and the update that closes the run
requires it to still be open, so exactly one of them closes it.

| Status | When |
|--------|------|
| `running` | Made with its items, and not every request has ended. |
| `completed` | Every request ended, none failed, every row found its entities. A request the source had no data for counts as a success: being told "there is none" is an answer. |
| `partial` | Every request ended, and at least one failed or left rows unplaced. Whatever arrived was stored. |
| `failed` | Every request ended and none succeeded. |
| `abandoned` | Closed by the sweep: some request never reported back, and the run sat still for longer than a retry could take. |

A request that is waiting for another attempt has **no record**. A retry is not an
outcome. The record appears when the request ends, whether by success, by a
failure that cannot pass, or by running out of attempts.

**The worker always attempts to close the run**, even when its own record was
refused. If a worker dies after it recorded the *last* request and before it
closed the run, the item that comes back finds its request already recorded and
must still be the one to close the run. Closing "only if I recorded it" would
leave that run open until a sweep. It costs one read, and it is harmless on a
run that is already closed.

**A retry shows the run is alive.** A request waiting for its next attempt touches
the run's last-progress time when the retry is queued. What the abandonment limit
must cover is therefore one wait, not a whole chain of retries.

**The same work cannot be imported twice at once.** `open_key` is the SHA-256 of
the provider and of every request (kind, indicators, areas, period and options),
with the codes and options sorted and the requests sorted, and with the page and
page size left out: paging is how a request is fetched, not what it covers. It is
built from the requests themselves, **not from the readable scope**, which is cut
short, and which different work can easily share. A unique key on `open_key`
refuses a second open run for the same work, and the key is **emptied when the run
closes**, which frees the work. Every database Drupal supports allows any number of
empty values in a unique key, so the rule binds only runs that are open.

**The run and its items are queued as one piece.** `ImportQueue::enqueue()` opens
the run and puts its items in one transaction, so a run is never left that counts
on items that were not queued. The queue's table is made **before** the
transaction, because a `CREATE TABLE` in the middle of one commits it, and a later
rollback then silently fails to undo the run. That is the situation of the first
import a site ever runs, and a test acts it out with a real `DatabaseQueue` and no
table.

**Abandoned runs are swept.** `RunSweeper` closes open runs that have not moved
for a day: with the status the records give if they are all in (the worker that
should have closed it died, and its item was lost), and as `abandoned` if a
request is missing. It closes nothing that moved recently. Queuing work whose
run was left behind calls the sweep once and tries again, so a crash cannot keep
work from being imported for ever. **Nothing calls the sweep on a schedule yet.**
That belongs to the scheduler.

**`ImportTask` is version 2.** A task carries its run's ID. An item written for
version 1 knows no run, so a run whose requests were queued then could never
close, and such an item is refused and logged. Nothing was queued under version 1
anywhere, since `oda_import` is enabled on no site.

## What each crash leaves

| The worker dies... | What the item does when it comes back |
|--------------------|----------------------------------------|
| after importing its rows, before recording | Imports the same rows again (the write is repeatable), records once. |
| after recording a request, before the queue deletes the item | Imports again, finds the request recorded, adds nothing. The run is exactly as it was. |
| after recording the last request, before closing the run | Finds the request recorded, and closes the run. |
| after queuing a retry, before the queue deletes the item | A second retry exists. Both run, and the request is counted once. The fetch is repeated: that is the cost. |
| with an item that cannot be read | It carries no run and cannot report. The run waits, and the sweep closes it as abandoned once it has sat still for long enough. |

## Consequences

* A finished import says when it started and ended, how many requests succeeded
  and failed, how many observations were written and how many rows could not be
  placed, and why the last failure failed, without anyone reading the log.
* **Counting is exact, but delivery is not exactly-once.** The same request can be
  *fetched* twice after a crash. Only the bookkeeping is protected, and the stored
  data is protected by the repeatable write.
* **The one hole counting cannot close** is an item that cannot be decoded: it
  knows no run, so only the sweep can close that run.
* **The default of a day assumes cron runs about hourly.** The retry policy waits at
  most an hour, and cron decides when a waiting item is picked up. A site that runs
  cron less often must raise `oda_import.run_sweeper`, or the sweep will close runs
  that are only waiting for cron.
* **The transaction covers the queue only if the queue is in the same database.** A
  site that puts its queue elsewhere loses that guarantee, and a run left half
  queued is closed as abandoned by the sweep.
* **Runs accumulate.** Nothing deletes old ones. A site that imports every day has
  a row for each. Deciding how long to keep them is a task for the scheduler.
* **The module cannot be uninstalled while runs exist**, because Drupal refuses to
  uninstall a module whose entity type has content. Delete the runs first.
* `oda_import` gains an install file with one table and one update, for a site
  that enabled the module before runs existed. Enabling the module on a new site
  makes both without the update, and the update is tested for both cases.
* The entities of the data model are not touched. No field was added to Area,
  Indicator or Observation, and an observation does not point at a run.

**Still out of scope:** the cron scheduler, Dataset configuration, a status page,
console commands, pruning old runs, and anything about Charts.
