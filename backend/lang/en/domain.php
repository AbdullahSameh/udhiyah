<?php

declare(strict_types=1);

return [
    'invalid_money' => 'The amount ":value" is not valid. Enter a number such as 5000 or 197.25.',
    'invalid_share' => 'The share ":value" is not valid. The smallest share is 1/7 of a cow and the largest is a whole cow, such as 1/4 or 3/7.',
    'invalid_weight' => 'The weight ":value" is not valid. Enter kilograms from 0.01 to 2000, such as 450.5.',
    'blank_value' => 'This value is required and cannot be left empty.',
    'text_too_long' => 'This text is too long. The limit is :max characters.',

    'concurrent_modification' => 'Someone else changed this at the same moment. Try again.',
    'stale_version' => 'This changed after you opened it. Check the current values and try again.',
    'season_closed' => 'This season is closed. Reopen it before making changes.',
    'season_mismatch' => 'These records do not belong to the same season.',
    'reason_required' => 'Write a reason for this change.',

    'season_year_taken' => 'There is already a season for this year.',

    'phone_required' => 'Enter at least one mobile number.',
    'invalid_phone' => 'The mobile number ":value" is not valid. Enter an Egyptian number of 11 digits, such as 01012345678.',
    'phone_already_registered' => 'This number is already registered to a customer.',
    'phone_limit_reached' => 'A customer can have two numbers at most. Release an old one first.',
    'cannot_release_last_phone' => 'This is the customer\'s only number. Add the new one first.',

    'reservation_not_active' => 'This reservation is cancelled and cannot be changed.',

    'agreed_count_reached' => 'Every agreed cow of this order is already registered. Amend the agreed count first.',
    'count_below_registered' => 'More cows than this are already registered. Remove the extra ones first.',
    'cow_removed' => 'This cow was removed from its order and cannot be used.',
    'duplicate_cow_tag' => 'Another cow from this farm has the same tag this season.',
    'invalid_count' => 'The count ":value" is not valid. Enter a number from 0 to :max.',

    'group_closed' => 'This group is closed. Reopen it first.',
    'participant_limit_reached' => 'This group already has 7 participants, which is the limit.',
    'group_capacity_exceeded' => 'This group does not have enough room for this share.',
    'reservation_already_grouped' => 'This reservation is already in a group.',

    'cow_already_assigned' => 'This cow is already assigned to a group.',
    'group_already_has_cow' => 'This group already has a cow. Use replace to change it.',
    'group_has_no_cow' => 'No cow is assigned to this group.',
    'cow_has_active_assignment' => 'This cow is assigned to a group. Unassign it first.',
];
