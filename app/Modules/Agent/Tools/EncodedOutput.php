<?php

namespace App\Modules\Agent\Tools;

/**
 * A tool payload as JSON text. `kept` is how many items of the payload's list survived the byte cap, so a tool can
 * report as seen only what the model was actually shown.
 */
final readonly class EncodedOutput
{
    public function __construct(public string $json, public int $kept) {}
}
