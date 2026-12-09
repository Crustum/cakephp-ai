<?php
declare(strict_types=1);

namespace Crustum\Ai\Enums;

enum StoreDocumentStatus: string
{
    case Completed = 'completed';
    case Pending = 'pending';
    case Failed = 'failed';
}
