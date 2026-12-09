<?php

namespace App\Modules\Listings\Retrieval;

use App\Shared\Retrieval\RetrievalMetrics as SharedRetrievalMetrics;

/**
 * The retrieval metrics of the listing evaluation (ADR 0047): the shared ones, kept under their name so the
 * evaluation command and its tests keep their imports.
 */
final class RetrievalMetrics extends SharedRetrievalMetrics {}
