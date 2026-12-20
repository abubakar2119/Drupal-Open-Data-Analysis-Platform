<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * Why no metadata came back for an indicator code.
 */
enum IndicatorLookupFailure: string {

  // The code cannot be requested: it does not have the form of a code.
  //
  // No request was sent.
  case Invalid = 'invalid';

  // The API refused the request or sent an answer that cannot be used.
  //
  // This is what an unknown indicator looks like: the API answers with an error
  // message. The message is kept.
  case ApiError = 'api_error';

  // The answer was fine, but it holds no indicator with the requested code.
  //
  // It may hold one with another code, for example one that differs only in
  // case. That is mentioned, and not used.
  case NotReturned = 'not_returned';

  // The answer holds several different descriptions of the requested code.
  //
  // None of them is used, because choosing one would be a guess.
  case Conflict = 'conflict';

}
