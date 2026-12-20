<?php

declare(strict_types=1);

namespace Drupal\oda_import\Queue;

use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\ObservationScope;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;

/**
 * Turns a task into something a queue can hold, and reads it back safely.
 *
 * A queue item is stored as serialized PHP. What is put in the queue here is a
 * **string**, so Drupal's own queue only ever serializes and unserializes a
 * string, and the objects inside it are restored by this class alone, with a
 * closed list of classes. A payload that names any other class does not come
 * back as that class: it comes back as an incomplete object, which is refused.
 * So a tampered or stale payload cannot make the worker build a service, open a
 * connection or call a closure.
 *
 * The plan is kept whole. It was considered to write the plan out as plain
 * arrays instead, which needs no allowed-class list at all. That was not done:
 * it would need an encoder and a decoder for thirteen value objects, and every
 * one of them is a place where a field can be dropped without anyone noticing.
 * The plan's own toArray(), which exists for showing a plan, already leaves the
 * metadata description out, and a worker without that description cannot place
 * the observations of an income group at all. One list of classes, checked by a
 * test, is the smaller thing to get right.
 */
final class TaskCodec {

  /**
   * Every class a queue item is allowed to be made of.
   *
   * All of them are final, readonly, provider-neutral value objects or enums.
   * A test fails if a task holds anything that is not in this list.
   *
   * @var list<class-string>
   */
  public const ALLOWED_CLASSES = [
    ImportTask::class,
    ImportPlan::class,
    PlanStatus::class,
    ObservationScope::class,
    DataRequest::class,
    DataKind::class,
    MetadataEntry::class,
    EntryStatus::class,
    MetadataDescription::class,
    AreaDescriptor::class,
    IndicatorDescriptor::class,
    MetadataProblem::class,
    MetadataFailure::class,
  ];

  /**
   * Returns what to put in the queue for a task.
   */
  public function encode(ImportTask $task): string {
    return serialize($task);
  }

  /**
   * Reads a queue item back.
   *
   * @param mixed $data
   *   Whatever the queue held.
   *
   * @return \Drupal\oda_import\Queue\ImportTask
   *   The task, with a version and a request this worker can run.
   *
   * @throws \Drupal\oda_import\Queue\InvalidTaskException
   *   If the item cannot be read, was written by another release, or does not
   *   hold the request it claims. Trying again would not help.
   */
  public function decode(mixed $data): ImportTask {
    if (!is_string($data) || $data === '') {
      throw new InvalidTaskException(sprintf('The queue item is %s, and an import task is stored as text.', get_debug_type($data)));
    }

    // A payload that cannot be read at all, and one that names a class this
    // list does not allow, both end here. Nothing of it is used.
    try {
      $restored = @unserialize($data, ['allowed_classes' => self::ALLOWED_CLASSES]);
    }
    catch (\Throwable $e) {
      throw new InvalidTaskException(sprintf('The queue item cannot be read: %s', $e->getMessage()), 0, $e);
    }
    if ($restored === FALSE) {
      throw new InvalidTaskException('The queue item is damaged and cannot be read.');
    }
    if ($restored instanceof \__PHP_Incomplete_Class) {
      throw new InvalidTaskException('The queue item holds a class an import task may not hold, so it was not restored.');
    }
    if (!$restored instanceof ImportTask) {
      throw new InvalidTaskException(sprintf('The queue item holds %s, and an import task was expected.', get_debug_type($restored)));
    }

    if ($restored->version !== ImportTask::VERSION) {
      throw new InvalidTaskException(sprintf(
        'The queue item was written for version %d of the plan, and this release runs version %d. It was not executed.',
        $restored->version,
        ImportTask::VERSION,
      ));
    }

    // Unserializing does not call a constructor, so a payload that was changed
    // can hold a task whose own parts are the wrong thing. Reading them is
    // therefore done where a failure to read is an answer, not a crash.
    // Unserializing calls no constructor, and a payload that was changed can
    // therefore hold a task whose plan is not a plan at all. PHP leaves such a
    // typed property unset, so reading it is done where a failure to read is an
    // answer and not a crash.
    try {
      $request = $restored->request();
      $requests = count($restored->plan->requests);
    }
    catch (\Throwable $e) {
      throw new InvalidTaskException(sprintf('The queue item cannot be read: %s', $e->getMessage()), 0, $e);
    }

    if ($request === NULL) {
      throw new InvalidTaskException(sprintf(
        'The queue item asks for request %d of a plan that holds %d. It was not executed.',
        $restored->requestIndex,
        $requests,
      ));
    }

    return $restored;
  }

}
