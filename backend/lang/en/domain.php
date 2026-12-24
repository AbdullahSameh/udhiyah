<?php

declare(strict_types=1);

return [
    'invalid_money' => 'The amount ":value" is not valid. Enter a number such as 5000 or 197.25.',
    'invalid_share' => 'The share ":value" is not valid. The smallest share is 1/7 of a cow and the largest is a whole cow, such as 1/4 or 3/7.',
    'invalid_weight' => 'The weight ":value" is not valid. Enter kilograms from 0.01 to 2000, such as 450.5.',
    'blank_value' => 'This value is required and cannot be left empty.',

    'concurrent_modification' => 'Someone else changed this at the same moment. Try again.',
    'stale_version' => 'This changed after you opened it. Check the current values and try again.',
    'season_closed' => 'This season is closed. Reopen it before making changes.',
    'season_mismatch' => 'These records do not belong to the same season.',
    'reason_required' => 'Write a reason for this change.',
];
