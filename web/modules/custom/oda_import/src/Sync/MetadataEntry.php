<?php

declare(strict_types=1);

namespace Drupal\oda_import\Sync;

use Drupal\oda_core\Model\DataKind;

/**
 * The outcome for one area or one indicator.
 *
 * An entity ID is present exactly when an entity is stored for the code, so a
 * caller that finds an ID can use it without looking at anything else.
 */
final readonly class MetadataEntry {

  /**
   * Constructs an entry.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   DataKind::Areas or DataKind::Indicators.
   * @param string $requested
   *   What the request called it. For a request for every area, the code.
   * @param \Drupal\oda_import\Sync\EntryStatus $status
   *   What became of it.
   * @param string $message
   *   The outcome in a sentence.
   * @param string|null $code
   *   The code it is stored under, when the provider described it.
   * @param string|null $name
   *   Its name, when the provider described it.
   * @param string|null $type
   *   The type of an area ("country" or "aggregate"), when it is known.
   * @param list<string> $aliases
   *   Other codes the provider's data uses for an area.
   * @param int|null $entityId
   *   The entity ID, when an entity is stored for the code.
   * @param list<string> $warnings
   *   What is odd about it, for example that the stored name differs.
   *
   * @throws \LogicException
   *   If an ID is given without a stored entity, or the other way round.
   */
  public function __construct(
    public DataKind $kind,
    public string $requested,
    public EntryStatus $status,
    public string $message,
    public ?string $code = NULL,
    public ?string $name = NULL,
    public ?string $type = NULL,
    public array $aliases = [],
    public ?int $entityId = NULL,
    public array $warnings = [],
  ) {
    if ($kind === DataKind::Observations) {
      throw new \LogicException('Only areas and indicators have entries.');
    }
    if ($status->hasEntity() !== ($entityId !== NULL)) {
      throw new \LogicException('An entry has an entity ID exactly when its status says an entity is stored.');
    }
  }

  /**
   * Returns a copy with another outcome.
   *
   * @param \Drupal\oda_import\Sync\EntryStatus $status
   *   The new status.
   * @param string $message
   *   The new message.
   * @param int|null $entityId
   *   The new entity ID, which must fit the status.
   * @param list<string> $warnings
   *   Warnings to add to the ones the entry has.
   */
  public function with(EntryStatus $status, string $message, ?int $entityId = NULL, array $warnings = []): self {
    return new self(
      $this->kind,
      $this->requested,
      $status,
      $message,
      $this->code,
      $this->name,
      $this->type,
      $this->aliases,
      $entityId,
      [...$this->warnings, ...$warnings],
    );
  }

  /**
   * Returns the entry as plain data, for logs, tests and JSON.
   *
   * @return array<string, mixed>
   *   The entry.
   */
  public function toArray(): array {
    return [
      'requested' => $this->requested,
      'status' => $this->status->value,
      'code' => $this->code,
      'name' => $this->name,
      'type' => $this->type,
      'aliases' => $this->aliases,
      'entity_id' => $this->entityId,
      'message' => $this->message,
      'warnings' => $this->warnings,
    ];
  }

}
