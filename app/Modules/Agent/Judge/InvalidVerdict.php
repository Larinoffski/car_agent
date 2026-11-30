<?php

namespace App\Modules\Agent\Judge;

use RuntimeException;

/** The judge model's reply is not a verdict that fits the schema. It is an error: a reply that cannot be read must never count as a pass. */
final class InvalidVerdict extends RuntimeException {}
