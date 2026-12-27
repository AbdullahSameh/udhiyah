<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/** An unfinished operation the team group was reminded of. */
#[Unguarded]
class DraftReminder extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'draft_id';
}
