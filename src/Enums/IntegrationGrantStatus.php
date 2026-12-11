<?php

namespace Feeder\Core\Enums;

enum IntegrationGrantStatus: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case REVOKED = 'revoked';
    case EXPIRED = 'expired';
}
