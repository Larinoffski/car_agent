<?php

namespace App\Modules\Leads\Enums;

enum LeadStatus: string
{
    case New = 'new';
    case Sent = 'sent';
    case Closed = 'closed';
}
