<?php

namespace Feeder\Core\Enums;

enum SelloraEligibilityStatus: string
{
    case ELIGIBLE = 'eligible';
    case INELIGIBLE = 'ineligible';
    case REQUIRES_REVIEW = 'requires_review';
}
