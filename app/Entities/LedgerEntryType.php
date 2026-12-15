<?php

declare(strict_types=1);

namespace App\Entities;

use GiacomoMasseroni\PHPCleanArchitecture\Contracts\EntityInterface;

/**
 * Why a user's credit balance changed.
 */
enum LedgerEntryType: string implements EntityInterface
{
    case Purchase = 'purchase';
    case WelcomeBonus = 'welcome_bonus';
    case GenerationCharge = 'generation_charge';
}
