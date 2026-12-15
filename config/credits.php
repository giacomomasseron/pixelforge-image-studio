<?php

return [

    // What users pay on top of Pixelforge's cost, in basis points (2500 = 25%).
    'markup_bps' => (int) env('CREDITS_MARKUP_BPS', 2500),

    // Credited once to every new account so it can generate straight away. 0 disables it.
    'welcome_bonus_dollars' => (int) env('CREDITS_WELCOME_BONUS_DOLLARS', 2),

    // The "Buy credits" packs, in whole dollars. No real payment is taken.
    'packs_dollars' => [5, 10, 25],

    // Operators allowed to open the admin report.
    'admin_emails' => array_values(array_filter(array_map(
        fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('ADMIN_EMAILS', '')),
    ))),

];
