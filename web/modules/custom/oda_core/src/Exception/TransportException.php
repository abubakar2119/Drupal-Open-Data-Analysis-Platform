<?php

declare(strict_types=1);

namespace Drupal\oda_core\Exception;

/**
 * The provider could not be reached, or it answered with an HTTP error.
 */
class TransportException extends DataProviderException {

  /**
   * Constructs the exception.
   *
   * @param string $message
   *   What happened.
   * @param int|null $statusCode
   *   The HTTP status code, or NULL when there was no response at all.
   * @param bool $retryable
   *   Whether the same request could work later.
   * @param \Throwable|null $previous
   *   The underlying error.
   */
  public function __construct(
    string $message,
    public readonly ?int $statusCode = NULL,
    private readonly bool $retryable = FALSE,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, 0, $previous);
  }

  /**
   * {@inheritdoc}
   */
  public function isRetryable(): bool {
    return $this->retryable;
  }

}
