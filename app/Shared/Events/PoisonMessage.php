<?php

namespace App\Shared\Events;

use RuntimeException;

/** A message that no retry can make processable: malformed, or naming something that does not exist. It goes to the dead-letter queue at once. */
final class PoisonMessage extends RuntimeException {}
