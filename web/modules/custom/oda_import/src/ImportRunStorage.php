<?php

declare(strict_types=1);

namespace Drupal\oda_import;

use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\oda_import\Entity\ImportRun;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Run\DuplicateRunException;
use Drupal\oda_import\Run\RequestStatus;
use Drupal\oda_import\Run\RunProgress;
use Drupal\oda_import\Run\RunStatus;
use Drupal\oda_import\Run\ScopeKey;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;

/**
 * Storage for import runs, and for the record of each request of a run.
 *
 * Several workers finish requests of the same run at the same time, in
 * different processes, and a worker can die between finishing a request and
 * the queue deleting its item, after which the item is handed out again. So
 * neither "add one to a counter" nor "read the run, work out the new status,
 * save the run" can be trusted: the first counts a request twice when its item
 * comes back, and the second loses one worker's answer when two of them write.
 *
 * What is done instead:
 *
 * - **Each request is recorded once, by the database.** One row per request in
 *   oda_import_run_request, with a unique key on the run and the request
 *   number. The second attempt to record the same request is refused by that
 *   key, not by any check this code makes, so it cannot be refused "nearly".
 * - **The record is written only while the run is open.** The insert selects
 *   from the run row with "finished IS NULL" as its condition, so a request
 *   that reports back after the run closed writes nothing at all. One
 *   statement, so there is no moment in between.
 * - **The status is worked out from those records**, when the last of them has
 *   arrived, and never added up along the way. Two workers that both see the
 *   last record both work out the same status from the same rows, and the
 *   update that closes the run requires it to still be open, so exactly one of
 *   them closes it.
 * - **Every change to a run requires it to be open.** That is what keeps a
 *   closed run closed, whatever arrives afterwards.
 *
 * The counters on the run row are a copy of those records, written once as the
 * run closes, so that reading a finished run costs one row. While a run is
 * open they are zero and progress() answers for it.
 */
class ImportRunStorage extends SqlContentEntityStorage {

  /**
   * The table that holds what became of each request of a run.
   */
  public const REQUEST_TABLE = 'oda_import_run_request';

  /**
   * Opens a run for a plan, and refuses a second one for the same work.
   *
   * @param \Drupal\oda_import\Plan\ImportPlan $plan
   *   The plan that is about to be queued.
   * @param string $scope
   *   What the run covers, for a person to read.
   * @param int $now
   *   The current time.
   *
   * @return \Drupal\oda_import\Entity\ImportRun
   *   The open run.
   *
   * @throws \Drupal\oda_import\Run\DuplicateRunException
   *   If the same work is already being imported. The database decides this,
   *   through the unique key on the open key, so two schedulers that ask at the
   *   same moment cannot both be told yes.
   */
  public function open(ImportPlan $plan, string $scope, int $now): ImportRun {
    $run = $this->create([
      'provider' => $plan->provider,
      'status' => RunStatus::Running->value,
      'scope' => $scope,
      'open_key' => ScopeKey::of($plan),
      'started' => $now,
      'changed' => $now,
      'requests_total' => count($plan->requests),
    ]);
    if (!$run instanceof ImportRun) {
      throw new \LogicException('The storage did not make an import run.');
    }

    try {
      $run->save();
    }
    catch (EntityStorageException $e) {
      // Saving wraps what the driver says, and the driver's words differ from
      // one database to the next, so the error is not read. The question that
      // matters is asked instead: is there an open run for this work? If there
      // is, the unique key refused this one and that is the answer. If there is
      // not, something else went wrong and it is passed on as it came.
      if (!$this->hasOpenRun($run->get('open_key')->value)) {
        throw $e;
      }
      throw new DuplicateRunException(sprintf(
        'The same work is already being imported for the provider "%s", so a second run was not started: %s',
        $plan->provider,
        $scope,
      ), 0, $e);
    }

    return $run;
  }

  /**
   * Tells whether a run for this work is open.
   *
   * @param mixed $openKey
   *   The name of the work, as ScopeKey makes it.
   */
  private function hasOpenRun(mixed $openKey): bool {
    if (!is_string($openKey) || $openKey === '') {
      return FALSE;
    }

    return $this->database->select('oda_import_run', 'r')
      ->fields('r', ['id'])
      ->condition('open_key', $openKey)
      ->isNull('finished')
      ->range(0, 1)
      ->execute()?->fetchField() !== FALSE;
  }

  /**
   * Records what became of one request, once and only once.
   *
   * @param int $runId
   *   The run the request belongs to.
   * @param int $index
   *   Which request of the plan it is.
   * @param \Drupal\oda_import\Run\RequestStatus $status
   *   What became of it.
   * @param int $attempt
   *   Which attempt reached this end.
   * @param int $written
   *   How many observations it wrote.
   * @param int $unresolved
   *   How many of its rows could not be placed.
   * @param string|null $error
   *   Why it failed, when it did.
   * @param int $now
   *   The current time.
   *
   * @return bool
   *   TRUE if this call recorded it. FALSE if it was already recorded (the
   *   queue item came back after a crash), or if the run has closed or is gone.
   *   Either way the record is not written twice.
   */
  public function recordRequest(int $runId, int $index, RequestStatus $status, int $attempt, int $written, int $unresolved, ?string $error, int $now): bool {
    // One statement does the things that matter: it writes nothing if the run
    // is not open any more, nothing for a request number the run does not have
    // (a damaged item must not be able to finish a run early), and the unique
    // key on (run_id, request_index) refuses a second record for the same
    // request. Selecting the values from the run row is what ties them
    // together without a moment in between.
    $sql = 'INSERT INTO {' . self::REQUEST_TABLE . '} '
      . '(run_id, request_index, status, attempts, finished, rows_written, rows_unresolved, last_error) '
      . 'SELECT :run, :index, :status, :attempt, :finished, :written, :unresolved, :error '
      . 'FROM {oda_import_run} r WHERE r.id = :run_id AND r.finished IS NULL AND :index_check < r.requests_total';

    try {
      // Drupal only lets a statement report how many rows it changed when its
      // caller says so, because not every database engine can say. The count is
      // the whole point here: one row means this call recorded the request, and
      // none means the run had closed.
      $statement = $this->database->prepareStatement($sql, [], TRUE);
      $statement->execute([
        ':run' => $runId,
        ':index' => $index,
        ':status' => $status->value,
        ':attempt' => $attempt,
        ':finished' => $now,
        ':written' => $written,
        ':unresolved' => $unresolved,
        ':error' => $error === NULL ? NULL : mb_substr($error, 0, 255),
        ':run_id' => $runId,
        ':index_check' => $index,
      ]);
    }
    catch (\PDOException | IntegrityConstraintViolationException $e) {
      // A statement that is run directly reports what the driver says, in the
      // driver's own class; only the query builders translate it. A refused
      // second record is the case this is for: the request is already recorded,
      // because its item was handed out again after a worker died between
      // recording it and the queue deleting the item.
      //
      // The error is not trusted to mean that, since the same family of errors
      // covers any constraint. The question that matters is asked instead: is
      // the request recorded? If it is, this is the duplicate. If it is not,
      // something else is wrong, and it is passed on as it came.
      if ($this->isRecorded($runId, $index)) {
        return FALSE;
      }
      throw $e;
    }
    if ($statement->rowCount() !== 1) {
      // The run has closed, or there is no such run.
      return FALSE;
    }

    // Say that the run is still being worked on, so that it is not taken for
    // abandoned. A run that closed in between is left alone.
    $this->database->update('oda_import_run')
      ->fields(['changed' => $now])
      ->condition('id', $runId)
      ->isNull('finished')
      ->execute();

    return TRUE;
  }

  /**
   * Tells whether a request of a run already has its record.
   *
   * @param int $runId
   *   The run.
   * @param int $index
   *   Which request of the plan it is.
   */
  private function isRecorded(int $runId, int $index): bool {
    return $this->database->select(self::REQUEST_TABLE, 'q')
      ->fields('q', ['id'])
      ->condition('run_id', $runId)
      ->condition('request_index', $index)
      ->range(0, 1)
      ->execute()?->fetchField() !== FALSE;
  }

  /**
   * Says that a run is still being worked on, if it is still open.
   *
   * A request that is waiting for another attempt has no record yet, and so
   * does not move the run's last-progress time by itself. Touching the run when
   * a retry is queued is what keeps a slow run from being taken for abandoned.
   *
   * @param int $runId
   *   The run.
   * @param int $now
   *   The current time.
   */
  public function touch(int $runId, int $now): void {
    $this->database->update('oda_import_run')
      ->fields(['changed' => $now])
      ->condition('id', $runId)
      ->isNull('finished')
      ->execute();
  }

  /**
   * Closes a run if every one of its requests has reported back.
   *
   * @param int $runId
   *   The run.
   * @param int $now
   *   The current time.
   *
   * @return \Drupal\oda_import\Run\RunStatus|null
   *   The status the run was closed with, or NULL if it is not finished yet, if
   *   it was already closed, or if another worker closed it first.
   */
  public function closeIfFinished(int $runId, int $now): ?RunStatus {
    $progress = $this->progress($runId);
    if ($progress === NULL || !$progress->isFinished()) {
      return NULL;
    }

    return $this->close($runId, $progress, $progress->outcome(), $now);
  }

  /**
   * Returns how far a run has got, counted from the record of each request.
   *
   * @param int $runId
   *   The run.
   *
   * @return \Drupal\oda_import\Run\RunProgress|null
   *   The numbers, or NULL if there is no such run.
   */
  public function progress(int $runId): ?RunProgress {
    $total = $this->database->select('oda_import_run', 'r')
      ->fields('r', ['requests_total'])
      ->condition('id', $runId)
      ->execute()?->fetchField();
    if ($total === FALSE || $total === NULL) {
      return NULL;
    }

    $select = $this->database->select(self::REQUEST_TABLE, 'q');
    $select->condition('run_id', $runId);
    $select->fields('q', ['status']);
    $select->addExpression('COUNT(*)', 'requests');
    $select->addExpression('SUM([rows_written])', 'written');
    $select->addExpression('SUM([rows_unresolved])', 'unresolved');
    $select->groupBy('q.status');

    $recorded = $failed = $partial = $written = $unresolved = 0;
    foreach ($select->execute() ?? [] as $row) {
      $count = is_numeric($row->requests) ? (int) $row->requests : 0;
      $recorded += $count;
      $written += is_numeric($row->written) ? (int) $row->written : 0;
      $unresolved += is_numeric($row->unresolved) ? (int) $row->unresolved : 0;
      if ($row->status === RequestStatus::Failed->value) {
        $failed += $count;
      }
      if ($row->status === RequestStatus::Partial->value) {
        $partial += $count;
      }
    }

    return new RunProgress(is_numeric($total) ? (int) $total : 0, $recorded, $failed, $partial, $written, $unresolved);
  }

  /**
   * Closes the runs that have been left behind.
   *
   * A run is left behind when one of its requests never reports back: its
   * queue item was lost, or it could not be read and so did not know which run
   * it belonged to. Such a run would otherwise stay open for ever and keep its
   * work from being imported again.
   *
   * A run that has in fact finished, and was only left open because the worker
   * that should have closed it died, is closed with the status its records
   * give. One that really is missing a request is closed as abandoned.
   *
   * @param int $idleSince
   *   Close open runs that last reported progress before this time. It must
   *   allow for every attempt a request may still make: a run whose requests
   *   are waiting to be tried again is not abandoned, only slow.
   * @param int $now
   *   The current time.
   *
   * @return array<int, string>
   *   The status each run was closed with, keyed by run ID.
   */
  public function closeAbandoned(int $idleSince, int $now): array {
    $ids = $this->database->select('oda_import_run', 'r')
      ->fields('r', ['id'])
      ->isNull('finished')
      ->condition('changed', $idleSince, '<')
      ->orderBy('id')
      ->execute()?->fetchCol() ?? [];

    $closed = [];
    foreach ($ids as $id) {
      $runId = (int) $id;
      $progress = $this->progress($runId);
      if ($progress === NULL) {
        continue;
      }
      $status = $progress->isFinished() ? $progress->outcome() : RunStatus::Abandoned;
      if ($this->close($runId, $progress, $status, $now) !== NULL) {
        $closed[$runId] = $status->value;
      }
    }

    return $closed;
  }

  /**
   * Returns what became of each request of a run, by request number.
   *
   * @param int $runId
   *   The run.
   *
   * @return array<int, array<string, mixed>>
   *   One record for each request that has reported back.
   */
  public function requestRecords(int $runId): array {
    $rows = $this->database->select(self::REQUEST_TABLE, 'q')
      ->fields('q', ['request_index', 'status', 'attempts', 'finished', 'rows_written', 'rows_unresolved', 'last_error'])
      ->condition('run_id', $runId)
      ->orderBy('request_index')
      ->execute()?->fetchAllAssoc('request_index') ?? [];

    $records = [];
    foreach ($rows as $index => $row) {
      $values = (array) $row;
      $records[(int) $index] = [
        'status' => (string) $values['status'],
        'attempts' => (int) $values['attempts'],
        'finished' => (int) $values['finished'],
        'rows_written' => (int) $values['rows_written'],
        'rows_unresolved' => (int) $values['rows_unresolved'],
        'last_error' => $values['last_error'] === NULL ? NULL : (string) $values['last_error'],
      ];
    }

    return $records;
  }

  /**
   * {@inheritdoc}
   *
   * Takes the records of each run's requests with it. Drupal makes no database
   * foreign keys, so nothing else would.
   *
   * @param array<int|string, \Drupal\Core\Entity\EntityInterface> $entities
   *   The runs to delete.
   */
  public function delete(array $entities): void {
    $ids = [];
    foreach ($entities as $entity) {
      $id = $entity->id();
      if ($id !== NULL) {
        $ids[] = $id;
      }
    }

    parent::delete($entities);

    if ($ids !== []) {
      $this->database->delete(self::REQUEST_TABLE)->condition('run_id', $ids, 'IN')->execute();
    }
  }

  /**
   * Writes the closing status and counters, if the run is still open.
   *
   * @param int $runId
   *   The run.
   * @param \Drupal\oda_import\Run\RunProgress $progress
   *   The numbers its records give.
   * @param \Drupal\oda_import\Run\RunStatus $status
   *   The status to close it with.
   * @param int $now
   *   The current time.
   *
   * @return \Drupal\oda_import\Run\RunStatus|null
   *   The status, if this call closed the run, and NULL if it was already
   *   closed by someone else.
   */
  private function close(int $runId, RunProgress $progress, RunStatus $status, int $now): ?RunStatus {
    $error = $this->database->select(self::REQUEST_TABLE, 'q')
      ->fields('q', ['last_error'])
      ->condition('run_id', $runId)
      ->condition('status', RequestStatus::Failed->value)
      ->isNotNull('last_error')
      ->orderBy('finished', 'DESC')
      ->range(0, 1)
      ->execute()?->fetchField();

    $fields = [
      'status' => $status->value,
      'finished' => $now,
      'changed' => $now,
      // The run is over, so the work it covers may be imported again.
      'open_key' => NULL,
      'requests_done' => $progress->succeeded(),
      'requests_failed' => $progress->failed,
      'rows_written' => $progress->written,
      'rows_unresolved' => $progress->unresolved,
    ];
    if (is_string($error) && $error !== '') {
      $fields['last_error'] = $error;
    }

    $affected = $this->database->update('oda_import_run')
      ->fields($fields)
      ->condition('id', $runId)
      ->isNull('finished')
      ->execute();

    if ($affected !== 1) {
      return NULL;
    }

    // The row was changed behind the entity API, so anything holding the old
    // one must not be believed.
    $this->resetCache([$runId]);

    return $status;
  }

}
