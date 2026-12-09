<?php

namespace App\Modules\Knowledge\Enums;

/**
 * What a dealer document is about: the filter of the retrieval and a column of the golden set.
 */
enum DocumentTopic: string
{
    case Warranty = 'warranty';
    case TradeIn = 'trade_in';
    case Financing = 'financing';
    case Service = 'service';
    case Returns = 'returns';
}
