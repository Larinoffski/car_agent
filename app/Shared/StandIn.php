<?php

namespace App\Shared;

/**
 * Marks an implementation of a swap point that stands in for a real one: the fake and the rule-based model client, the
 * hashing embedder, the glossary translator, the log event bus. `app:ready` lists every bound one and, in staging and
 * production, fails while one is bound unless it is told to allow them. The one place that knows which they are.
 */
interface StandIn {}
