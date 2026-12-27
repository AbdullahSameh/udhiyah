<?php

declare(strict_types=1);

use App\Domain\Team\TeamGroupService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('refuses an impossible team group in the database', function (array $values) {
    app(TeamGroupService::class)->get();
    expect(fn () => DB::table('team_group')->update($values))->toThrow(QueryException::class, '23514');
})->with([
    'another row' => [['id' => 2]],
    'a chat without a state' => [['chat_id' => -5]],
    'a state without a chat' => [['status' => 'active']],
    'an unknown state' => [['status' => 'asleep', 'chat_id' => -5]],
    '0 hours' => [['overdue_hours' => 0]],
    '73 hours' => [['overdue_hours' => 73]],
    'an unknown language' => [['locale' => 'fr']],
]);
