# ODA Import

Imports data safely and repeatably. It knows **how** to import (what a provider
says its areas and indicators are, which entities exist, what to fetch, when to try
again) but not **what** a particular provider's data looks like.

**Status: built in part (M3 tasks 3 and 4, and the run record).** Metadata
synchronization, the import planner, the queue and its worker, and the record of each
import run are built and tested. **Cron scheduling, Dataset configuration, a status
page and console commands are not built yet**, so nothing starts an import by itself:
something has to call `ImportQueue::enqueue()`.

It depends on `oda_core` only (the `DataProvider` contract, the optional metadata
capability, the entity ID mapper, and the entities). It does **not** depend on
`oda_worldbank`. Providers plug in, so this module stays reusable.

## What it does today

```
 1. PLAN    ImportPlanner::plan($providerId, $scope)
            find the provider, check the scope             (nothing sent)
            provider->describeMetadata($scope)             (the network)
            create the missing Area and Indicator entities
            read the entity IDs back
            ─► ImportPlan: statuses, IDs, one request per indicator

 2. QUEUE   ImportQueue::enqueue($plan)
            one item for each request, each holding the whole plan

 3. IMPORT  ObservationImportWorker (on cron, or by hand)
            provider->fetch($request), page by page        (the network)
            provider->normalizeWithMetadata($response, $plan->metadata)
            look the entity IDs up again, in bulk
            ObservationStorage::upsertMultiple($rows)      (the only write)
```

| Class | Responsibility |
|-------|----------------|
| `Plan\ImportPlanner` (service `oda_import.planner`) | Plans an import. Never writes an observation. |
| `Plan\ImportPlan`, `PlanStatus`, `ObservationScope`, `PeriodSpan` | The plan: statuses, IDs, requests, problems, warnings, the most observations the import can bring. Plain data. |
| `Sync\MetadataSynchronizer` (service `oda_import.metadata_synchronizer`) | **The only code that saves Area and Indicator entities.** Create only. |
| `Sync\SyncReport`, `MetadataEntry`, `EntryStatus`, `MetadataSyncException` | What synchronization did, entry by entry. |
| `Queue\ImportQueue` (service `oda_import.queue`) | Puts an approved plan in the queue, one item per request, and queues later attempts. |
| `Queue\ImportTask`, `TaskCodec`, `InvalidTaskException` | The queue payload, and reading it back safely. |
| `Queue\RetryPolicy` (service `oda_import.retry_policy`) | How often to try again, and how long to wait. |
| `Run\ObservationImporter` (service `oda_import.observation_importer`) | **The only code that writes observations.** Runs one request. |
| `Run\ImportOutcome`, `OutcomeStatus` | What one request did, in numbers. |
| `Plugin\QueueWorker\ObservationImportWorker` | Turns an outcome into what the queue should do, and tells the run. |
| `Entity\ImportRun`, `ImportRunStorage`, `ImportRunStorageSchema` | One row for each import, and **the only code that writes the record of a run**. |
| `Run\RunStatus`, `RequestStatus`, `RunProgress`, `ScopeKey` | What became of a run and of a request, how far a run has got, and the name of the work a plan covers. |
| `Run\RunSweeper` (service `oda_import.run_sweeper`), `DuplicateRunException` | Closes runs that were left behind. Refuses the same work twice. |

```php
use Drupal\oda_core\Model\DataRequest;

$planner = \Drupal::service('oda_import.planner');
$scope = DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'XD'], '2020', '2022');

$plan = $planner->plan('worldbank', $scope, dryRun: TRUE);   // a preview: stores nothing
$plan = $planner->plan('worldbank', $scope);                 // creates what is missing

$plan->status;            // PlanStatus::Ready, Partial or Blocked
$plan->isExecutable();    // FALSE for a dry run, a blocked plan or an empty one
$plan->areaId('HIC');     // the area's entity ID (the code it is stored under)
$plan->problems();        // the entries that cannot be used, with reasons
$plan->requests;          // one DataRequest for each indicator that can be imported
$plan->metadata;          // what the provider said, for normalizeWithMetadata()
$plan->toArray();         // JSON-safe: to show, log or keep
```

Then run it:

```php
$queue = \Drupal::service('oda_import.queue');
$run = $queue->enqueue($plan);   // opens a run, queues one item for each request
$queue->count();                 // how many items are waiting
$queue->runStorage()->progress((int) $run->id());   // how far the run has got
```

`enqueue()` refuses a preview, and refuses with `DuplicateRunException` work that is
already being imported.

From there cron does the rest (`ddev dr cron`), or an item can be run by hand with
Drupal's queue API. Nothing schedules a plan by itself.

## Import runs

An import is recorded as it runs. **Queuing a plan opens a run**, and the run and
its items are queued in one transaction, so a run is never left that counts on items
that were not queued.

| Where | What |
|-------|------|
| `oda_import_run` (entity `ImportRun`) | One row for each import: provider, status, when it started, last moved and finished, a readable scope, how many requests there are, counters, and the last error. **No copy of the plan**: each queue item carries that. A run is a few hundred bytes. |
| `oda_import_run_request` (a table) | One row for each request that has **ended**: its status, the attempt that ended it, when, how many rows it wrote and left unplaced, and its error. **Unique on (run, request number).** |

**A request is recorded once, and the database makes sure.** The record is written
by one statement that also checks the run is still open and that the request is one
the run has. A second record of the same request is refused by the unique key, which
is what makes a queue item that comes back after a crash harmless: it adds nothing
and changes nothing. A request that reports back after its run has closed writes
nothing at all.

**The status is read from those records, never counted up.** When the last record is
in, the run's status is worked out from them and written once, together with the
counters. Several workers can finish requests of one run at the same moment, and
exactly one of them closes it.

| Status | When |
|--------|------|
| `running` | Not every request has ended. |
| `completed` | Every request ended, none failed, every row found its entities. "The source has nothing" counts as a success. |
| `partial` | Every request ended, and at least one failed or left rows unplaced. What arrived is stored. |
| `failed` | Every request ended and none succeeded. |
| `abandoned` | Closed by the sweep: a request never reported back. |

A request that is waiting for another attempt has **no record**: a retry is not an
end. It touches the run when the retry is queued, so a slow run is not taken for
abandoned.

**The same work cannot be imported twice at once.** A run holds a key made from the
provider and from **every request** (indicators, areas, period and options, sorted;
the page and page size left out), not from the readable scope. A unique key refuses a
second open run for the same work, and the key is emptied when the run closes. Two
schedulers that ask at the same moment cannot both be told yes, because the database
decides.

**What each crash leaves** (all of them are tested):

| The worker dies... | What happens when the item comes back |
|--------------------|----------------------------------------|
| after importing, before recording | The rows are imported again (no change), and the request is recorded once. |
| after recording, before the queue deletes the item | It imports again, finds the request recorded, and adds nothing. The run is exactly as it was. |
| after recording the last request, before closing the run | It finds the request recorded and closes the run. |
| after queuing a retry, before the queue deletes the item | Two retries exist. Both run. The request counts once. |
| and the item cannot be read | It knows no run and cannot report. The sweep closes the run as abandoned. |

**The sweep.** `RunSweeper::sweep()` closes open runs that have not moved for a day,
with the status their records give if every request had in fact reported, and as
`abandoned` if one is missing. It leaves recent runs alone. Queuing work whose run
was left behind calls it once and tries again. **Nothing runs it on a schedule yet.**
A day assumes cron runs about hourly: change the last argument of
`oda_import.run_sweeper` if yours runs less often.

A run is kept for ever: nothing deletes old ones, and the module cannot be
uninstalled while runs exist.

## The queue item

One item is made **for each request of a plan**, and each carries the whole plan.
That is what lets a plan be half done safely: the queue is the record of what is
left, so a request that fails leaves the others alone and a retry fetches only what
failed. The cost is that the plan is repeated in each item: a plan covering every
World Bank area (296) and one indicator measures **166,175 bytes**, once per
indicator.

| Field | What it is |
|-------|------------|
| `taskId` | Names this unit of work in the log, and stays the same across its retries. |
| `plan` | The whole `ImportPlan`, metadata description included. It is needed: an observation names its area by a code only the description connects to a stored one. |
| `requestIndex` | Which request of the plan this item runs. |
| `attempt` | Which attempt this is, counted from 1. |
| `notBefore` | The time before which it must not run. A retry sets it, because a queue cannot delay an item that does not exist yet. |
| `runId` | The run this request belongs to. What became of the request is recorded against it. |
| `version` | The shape of the payload. **2** since runs were added. See below. |

**How it is stored.** The item holds **text**: `TaskCodec::encode()` serializes the
task, so Drupal's queue only ever serializes a string. Reading it back uses a
**closed list of the thirteen classes** a task may contain
(`TaskCodec::ALLOWED_CLASSES`), all of them plain readonly value objects and enums.
A payload naming anything else does not come back as that class, so no service,
connection or closure can be built from a payload that was changed. A test reads a
real payload and fails if a task ever comes to hold a class the list has not.

**Versioning.** `ImportTask::VERSION` is checked before anything runs. Raise it when
a field a worker needs changes. These are all refused, logged and dropped, and
**none of them is ever read as "a plan with nothing in it"**:

* a version this release does not know;
* a payload that is not text, is empty, is damaged or is some other object;
* a payload naming a class the list does not allow;
* an item asking for a request the plan does not have;
* an item written for version 1, which knows no run: a run whose requests were queued
  then could never close. Nothing was ever queued under version 1.

## The worker

Drupal reads the end of `processItem()` as the answer: an item whose worker returns
is deleted, and an item whose worker throws is **left in the queue and run again**.
So the worker never lets a failure of the source escape, and arranges retries
itself.

| What happened | The worker | The queue |
|---------------|------------|-----------|
| Stored, wholly or in part | returns | deletes the item |
| The source had nothing | returns | deletes the item |
| A fault that may pass, attempts left | queues the next attempt, returns | deletes this item; the successor holds the work |
| A fault that may pass, no attempts left | logs an error, returns | deletes the item |
| A fault that will not pass | logs an error, returns | deletes the item |
| The item cannot be read | logs an error, returns | deletes the item |
| Not due yet | throws `DelayedRequeueException` | holds it back, no attempt used |

Its `cron` time is **300 seconds**, which is both how long cron may spend on this
queue and how long an item is claimed for. A single World Bank request was measured
at 15 to 39 seconds, and a request may have several pages, so a shorter lease would
let a second worker claim an item that is still being imported.

## Retries

| Setting | Default | Where to change it |
|---------|---------|--------------------|
| Attempts in all | 4 | `arguments` of `oda_import.retry_policy` in `oda_import.services.yml` |
| Wait after the first failure | 60 seconds | the same |
| Longest wait | 3600 seconds | the same |

The wait doubles each time (60, 120, 240...), capped, with **half fixed and half
random**, so items that failed together do not all come back in the same second. A
minute is the first wait rather than a moment because of what an outage looked like:
on 2026-12-18 the World Bank data service hung and then served 502s for about six
minutes while its metadata service answered normally, then recovered by itself.

**Tried again:** HTTP 429 and every 5xx (502, 503 and 504 included), a connection or
read timeout, a transfer that broke off, and a write the database refused.

**Not tried again:** an unknown provider, a provider that cannot place rows, an
invalid request, an answer that cannot be used (an API error sent with HTTP 200
among them), a row the storage refuses, and an item that cannot be read.

`Retry-After` is honoured if a provider ever reports one, and no provider does
today: the World Bank sends none, and the neutral `TransportException` has no field
to carry one.

## What one import does with the rows

1. **Every page first.** Nothing is written until the whole request is in hand, so a
   request that fails half way is retried whole and the write stays in one piece. At
   most 50 pages.
2. **The provider places the rows**, with the plan's own metadata description
   (`normalizeWithMetadata()`). This is what keeps an income group's observations,
   which carry no 3-letter code of their own.
3. **The entity IDs are looked up again, in bulk** — one query for the areas and one
   for the indicators, whatever the number of rows. The plan's IDs were true when it
   was made; an area deleted since would otherwise become an observation pointing at
   nothing, because the database has no foreign keys. A row whose code no longer
   resolves is counted and named, never dropped in silence.
4. **`ObservationStorage::upsertMultiple()` writes them**, with its validation, its
   single transaction, its chunks of 1,000 and its cache invalidation untouched. So
   importing the same answer twice changes nothing, and a row the storage refuses
   rolls the whole batch back.

A missing value stays NULL and is never turned into 0. A quality flag and the
source's own period are kept as they came.

## What the log says

One line for each unit of work, on the `oda_import` channel: `info` when all of it
was stored or the source had nothing, `warning` when some rows could not be placed
or the request will be tried again, `error` when it failed or was dropped. Each
line names the provider, the task, what was asked for (codes and periods only), and
the counts:

```
[info] Import task 7f3c… for worldbank: SP.POP.TOTL for 5 area(s)
(XD, XM, XN, XT, XY), 2022. imported: 5 received, 5 normalized,
5 written (5 new, 0 updated), 0 unresolved, 1 page(s), attempt 1.
Unresolved: none

[warning] ... retry: 0 received, 0 normalized, 0 written (0 new, 0 updated),
0 unresolved, 0 page(s), attempt 1. Page 1 could not be fetched: The World Bank
API answered with HTTP 502.. Unresolved: none. Trying again in 30 seconds,
as attempt 2 of 4
```

(Both are real lines, wrapped here to fit. The second is from the saved 502.)

Nothing of the site, of a person or of a credential is in it, and no response body.

## Metadata synchronization

For each area and indicator a provider describes, `MetadataSynchronizer` finds out
what is stored and reports one `EntryStatus`:

| Status | Meaning |
|--------|---------|
| `Reused` | One entity already has the code. It is used **as it is**: no field is updated. A different name, type, description or source is a warning. |
| `Created` | It was missing, and this run stored it. (`WouldCreate` in a dry run, which stores nothing.) |
| `Unknown` | The provider does not know the code. |
| `Invalid` | The code or its details cannot be stored: no known area type, a code not in capitals, or the entity fails its own validation. |
| `Ambiguous` | Several candidates and none is chosen: the provider describes the code in several ways, or several entities have it. |
| `CaseMismatch` | An entity exists that differs only in case. It is reported, not used, and nothing is created beside it. |

* **The area type is always set explicitly.** An area with no known type is refused.
  The entity's default (`country`) is never relied on.
* **Create only.** Updating stored names would need a rule for who wins over an edit
  made on the site. That rule is not decided ([ADR 0011](../../../../docs/adr/0011-metadata-synchronization-and-import-planning.md)).
* **All or nothing for storage.** Everything created in one run is saved in one
  transaction. A failure rolls it back and throws `MetadataSyncException`. A code that
  could not be described does not stop the others.
* **Few queries.** Existing entities are found with the read-only mapper, one query for
  each batch of 200 codes. A new entity costs its own validation query.
* **Repeatable.** Running again finds what the first run created and creates nothing.
* **Logged once.** A run that created something or found a problem writes one line to
  the `oda_import` channel. A dry run writes none.

## The plan

| Status | Meaning |
|--------|---------|
| `Ready` | Every area and indicator that was asked for can be imported. |
| `Partial` | Some can. The plan covers those and lists the rest with their reasons. |
| `Blocked` | Nothing can be imported: no indicator or no area is usable. The plan is not executable. |

The plan holds **one request for each usable indicator**, because a provider may accept
one indicator at a time, and a queue worker takes one unit at a time. Its request areas
are the names of the scope that lead to a usable area, in the order given. A request
for every area keeps its keyword. `expected` is a ceiling (indicators times areas times
periods), not a promise.

### Example

A plan for `SP.POP.TOTL` and one indicator that does not exist, for Brazil, the
high-income group (asked for as `XD`) and an unknown area, 2020 to 2022, on an empty
database. It came from the saved World Bank responses, with no network. Zero counts and
some fields are left out here (`ImportPlan::toArray()` has them all):

```json
{
  "provider": "worldbank",
  "status": "partial",
  "dry_run": false,
  "executable": true,
  "summary": {
    "areas": {"created": 2, "unknown": 1},
    "indicators": {"created": 1, "unknown": 1}
  },
  "areas": [
    {"requested": "BRA", "status": "created", "code": "BRA", "name": "Brazil",
     "type": "country", "aliases": ["BR"], "entity_id": 1},
    {"requested": "XD", "status": "created", "code": "HIC", "name": "High income",
     "type": "aggregate", "aliases": ["XD"], "entity_id": 2},
    {"requested": "ZZZ", "status": "unknown", "code": null, "entity_id": null,
     "message": "The areas list has no area with the code ZZZ."}
  ],
  "indicators": [
    {"requested": "SP.POP.TOTL", "status": "created", "code": "SP.POP.TOTL",
     "name": "Population, total", "entity_id": 1},
    {"requested": "NOT.AN.INDICATOR", "status": "unknown", "code": null, "entity_id": null,
     "message": "The API reported error 120 (Invalid value): The provided parameter value is not valid ([0].message[0])"}
  ],
  "requests": [
    {"indicators": ["SP.POP.TOTL"], "areas": ["BRA", "XD"],
     "period_from": "2020", "period_to": "2022"}
  ],
  "expected": {"indicators": 1, "areas": 2, "periods": 3, "requests": 1, "max_observations": 6}
}
```

The same scope planned again reports `reused` for the three entities that exist and
creates nothing. The same scope as a dry run reports `would_create`, has
`"dry_run": true` and `"executable": false`, and stores nothing. No observation was
fetched or stored in any of the three.

What it does with trouble:

| Situation | Result |
|-----------|--------|
| Unknown provider, one that cannot describe metadata or supply observations, or a scope the provider refuses | `InvalidRequestException`. Nothing is sent or stored. |
| The source cannot be reached, or answers with an error | The `TransportException` is passed on, with its retry flag. Nothing is stored. |
| An answer that cannot be used | `InvalidResponseException`. Nothing is stored. |
| A description that is not the provider's | `InvalidResponseException`. |
| One code unknown, invalid, conflicting or ambiguous | Its entry says so, the others go on, and the plan is `Partial` or `Blocked`. |
| Storing fails | Rolled back, `MetadataSyncException`. |
| A requested code the provider neither described nor reported | It becomes an `Unknown` entry. It is never dropped without a trace. |
| An area or indicator the provider described but nobody asked for | Set aside, with a warning. |

The planner reads the IDs back from storage after synchronizing. The plan holds what
was read, not what the synchronizer reported, and corrects or marks an entry if the two
differ.

## Known limits

* **The provider's 2-letter code is not stored.** The Area entity has no field for it, so
  the entity cannot say that `XD` means `HIC`. The plan carries it in `metadata`, and a
  worker must pass that to `normalizeWithMetadata()`. A field needs the owner's
  approval.
* **Stored entities are never refreshed from the provider.**
* **A plan costs network.** Planning with the World Bank reads the whole areas list.
* The plan is not saved, and planning is not locked: two plans for the same new code at
  once would race, and the second would fail on the unique key and roll back. A
  scheduler (later) must plan once, under a lock.
* **There is no page that shows a run.** A run is a row, and the log has a line for
  each task. A status page is a later task.
* **Delivery is at least once.** After a crash the same request can be *fetched* twice.
  The numbers are right, because each request is recorded once, and the stored data is
  right, because the write is repeatable. Only the second fetch is wasted.
* **A damaged queue item leaves its run open** until the sweep closes it, because it
  carries no run to report to. Nothing runs the sweep on a schedule yet.
* **The queue and the run share a transaction only if the queue is in the same
  database.** Another queue backend loses that, and a run left half queued is closed
  as abandoned.
* **Runs are never pruned.**
* **A queue item carries its whole plan.** 166,175 bytes measured for a plan
  covering every World Bank area, repeated once per indicator. Bounded, and the
  price of each item being able to run on its own.
* **A request that fails on a later page is fetched again from page 1.** Nothing is
  written until all of it is in hand.
* `Retry-After` cannot be honoured yet, because no provider reports one.

## Planned parts (not built)

| Part                | Drupal API                                                    | Responsibility                                                                   |
|---------------------|---------------------------------------------------------------|----------------------------------------------------------------------------------|
| Scheduler           | Cron API (`#[Hook('cron')]`), State API, `Lock`               | Finds datasets that are due, plans them, enqueues them, and runs the sweep.      |
| Console commands    | Symfony Console commands in `src/Command/`                    | Run an import, show a plan, or show status from the terminal.                    |

### Console commands and Drush 15

In Drupal 12 with Drush 15, `drush` is a thin layer over Drupal core's own `dr`
console. It **no longer discovers Drush-style command classes** inside modules.
Commands in this module will therefore be plain Symfony Console commands using
`#[AsCommand]` in `src/Command/`. Core's `ConsoleCompilerPass` registers them
automatically, and `ddev dr oda:import ...` will run them. (Verified in
`web/core/lib/Drupal/Core/DependencyInjection/Compiler/ConsoleCompilerPass.php`.)

### What the scheduler still has to decide

1. Which datasets are due. There is no Dataset configuration entity yet, so the
   scope of an import is whatever the caller passes.
2. When to run the sweep, and how long to keep old runs. The database already
   refuses the same work twice, so a lock is only needed to avoid planning it twice
   (planning reads the source's whole areas list).
3. Whether to skip a fetch when the source's `lastupdated` has not changed since the
   last run. The provider already reports it in the provenance of a result; nothing
   keeps it between runs.

## Tests

```bash
ddev phpunit web/modules/custom/oda_import
```

No test uses the internet. Providers are a stub or the World Bank with a mocked HTTP
client and saved fixtures.

| Test | What it proves |
|------|----------------|
| Unit `ScopeGuardTest` | Each thing this module may now do is allowed **in one named file** and forbidden everywhere else: creating entities only in `MetadataSynchronizer`, writing observations only in `ObservationImporter`, using a queue only in `ImportQueue` and the worker. Cron, batches, a record of a run, deleting and any provider's name stay forbidden outright. |
| Unit `PeriodSpanTest`, `MetadataEntryTest`, `SyncReportTest`, `ImportPlanTest` | The plain objects. |
| Unit `RetryPolicyTest` | Bounded attempts, the doubling wait, the jitter, the cap, and a wait a source asks for. |
| Kernel `MetadataSynchronizerTest` | Create, reuse, never update, explicit types, case, ambiguity, duplicates, invalid input, failure and rollback, idempotency, bounded queries, dry run, logging. |
| Kernel `ImportPlannerTest` | The plan for a stub provider: statuses, requests, scope, errors, read-back, `fake_weather`, provider neutrality, and that no query touches `oda_observation`. |
| Kernel `WorldBankPlanningTest` | The same with the real World Bank provider: the five income groups, partial plans, API failures, idempotency, and that a plan's requests are accepted by the provider. |
| Kernel `ImportQueueTest` | One item per request; a plan that survives the real queue whole; that a task holds only the classes the codec allows; and that a wrong version, a damaged, tampered, foreign or empty payload, a missing request and a preview are each refused with a reason. |
| Kernel `ObservationImportTest` | Importing, an empty answer, every page, the page limit, each way a source can fail (429, 500, 502, 503, 504, timeouts, unusable answers) told apart as retryable or not, an unknown provider, a provider without the capability, idempotency, changed values, NULL values and flags, duplicate rows, a row whose area or indicator was deleted, a row the storage refuses (rollback), bulk lookups, and that only observations are written. |
| Kernel `ImportWorkerTest` | The queue lifecycle: what is deleted, what is queued again, what is held back, and that the last attempt is the last. Also that one request failing leaves the others' data alone, and that a retry fetches only what failed. |
| Unit `RunProgressTest`, `ScopeKeyTest` | How a run's status is worked out from its requests, and that the key of the work changes with everything that changes the work and with nothing else. |
| Kernel `ImportRunSchemaTest` | The two tables, their unique keys and indexes, NOT NULL, that the same work cannot have two open runs (the database refuses it, not only the code), that closed runs may share the empty key, that a run holds no copy of the plan, and that the data model was not touched. |
| Kernel `ImportRunRecordingTest` | Recording once, refusing a second, nothing recorded for a closed run, a missing run or a request number the run lacks, a failure that is not a duplicate is not swallowed, every status derivation, and **every order two workers can interleave in, on two separate database sessions**, for the same request and for different ones. Also **five real processes** racing for forty requests: each recorded once, the run closed once. |
| Kernel `ImportRunCrashTest` | A crash at each point of a worker's life (after importing, after recording, after recording the last request, after queuing a retry), two workers in the middle of the same request at once, retry exhaustion, a request that fails for good beside one that worked, and the first-ever enqueue on a site with no queue table. |
| Kernel `ImportRunSweepTest` | What is abandoned and what is only slow, the exact edge of the limit, a finished-but-unclosed run getting its real status, a retry keeping its run alive, a late request changing nothing, and queuing work whose run was left behind. |
| Kernel `ImportRunUpdateTest` | The update that gives a site from before runs existed both tables, and that it is repeatable. |
| Kernel `WorldBankImportTest` | The real thing, end to end, from the saved live answers: all five income groups stored as `HIC`, `LIC`, `LMC`, `UMC` and `INX`; the real 266-row answer for every area imported whole; either code of a group reaching the same row; importing twice changing nothing; a 200 error not retried; and 429, 500, 502, 503 and 504 retried with the plan kept whole. |

## Not in this module

* Anything specific to World Bank. That is `oda_worldbank`.
* Entity definitions and bulk storage. That is `oda_core`.
* Charts and pages. Those are Views and the Charts module.

See also `docs/architecture.md`, `docs/implementation-roadmap.md` and
[ADR 0011](../../../../docs/adr/0011-metadata-synchronization-and-import-planning.md)
at the project root.
