<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;

/**
 * Names the work a plan covers, so that it cannot be imported twice at once.
 *
 * Two plans made at different moments for the same data must come out with the
 * same name, and two plans for anything different must not. The name is
 * therefore worked out from the requests themselves, in a form where nothing
 * that does not change the work can change the name:
 *
 * - The provider is part of it: the same codes at two sources are two imports.
 * - Each request contributes its kind, its indicators, its areas, its period
 *   and its provider-specific options.
 * - Codes and options are sorted, and so are the requests, because the order
 *   in which they happen to be listed is not part of what is being imported.
 * - The page number is left out: paging is how a request is fetched, not what
 *   it covers. The page size is left out for the same reason.
 *
 * The readable summary of a run is not used for this. It is written for a
 * person to read, it is cut short when it is long, and two different scopes can
 * easily read the same.
 */
final class ScopeKey {

  /**
   * How many characters of the digest are kept.
   *
   * The whole SHA-256 digest, in hexadecimal. Shortening it would only save
   * bytes in one column and make a collision thinkable.
   */
  public const LENGTH = 64;

  /**
   * Returns the name of the work a plan covers.
   *
   * @param \Drupal\oda_import\Plan\ImportPlan $plan
   *   The plan.
   *
   * @return string
   *   A 64-character hexadecimal digest.
   */
  public static function of(ImportPlan $plan): string {
    $requests = array_map(self::canonical(...), $plan->requests);
    sort($requests, SORT_STRING);

    return hash('sha256', (string) json_encode([
      'provider' => $plan->provider,
      'requests' => $requests,
    ], JSON_THROW_ON_ERROR));
  }

  /**
   * Returns one request in the form the name is made from.
   *
   * @param \Drupal\oda_core\Model\DataRequest $request
   *   The request.
   *
   * @return string
   *   The request as text, with everything in a settled order.
   */
  private static function canonical(DataRequest $request): string {
    $indicators = $request->indicators;
    sort($indicators, SORT_STRING);
    $areas = $request->areas;
    sort($areas, SORT_STRING);
    $options = $request->options;
    ksort($options, SORT_STRING);

    return (string) json_encode([
      'kind' => $request->kind->value,
      'indicators' => $indicators,
      'areas' => $areas,
      'from' => $request->periodFrom,
      'to' => $request->periodTo,
      'options' => $options,
    ], JSON_THROW_ON_ERROR);
  }

}
