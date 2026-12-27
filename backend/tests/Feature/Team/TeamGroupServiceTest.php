<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Shared\ActorContext;
use App\Domain\Team\Exceptions\GroupCodeInvalid;
use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupService;
use App\Domain\Team\TeamGroupStatus;

function team(): TeamGroupService
{
    return app(TeamGroupService::class);
}

it('links one group with a code that works once and for 15 minutes', function () {
    $u = user();
    expect(team()->get())->status->toBe(TeamGroupStatus::Unlinked)->locale->toBe('ar')->overdue_hours->toBe(4);

    $code = team()->issueCode(actor());
    expect(TeamGroup::sole()->code_hash)->toBe(hash('sha256', $code));
    $this->travel(16)->minutes();
    expect(fn () => team()->link($code, ActorContext::telegram($u), -5, 'فريق'))->toThrow(GroupCodeInvalid::class);

    $code = team()->issueCode(actor());
    $group = team()->link(strtolower($code), ActorContext::telegram($u), -5, 'فريق');
    expect($group)->status->toBe(TeamGroupStatus::Active)->chat_id->toBe(-5)->title->toBe('فريق')->linked_by_user_id->toBe($u->id)
        ->and(fn () => team()->link($code, ActorContext::telegram($u), -6, 'آخر'))->toThrow(GroupCodeInvalid::class)
        ->and(AuditLog::where('action', 'team_group.linked')->sole()->actor_user_id)->toBe($u->id);
});

it('moves to another group with a new code, and starts again from there', function () {
    $u = user();
    $first = team()->link(team()->issueCode(actor()), ActorContext::telegram($u), -5, 'فريق');
    $this->travel(1)->hours();
    $again = team()->link(team()->issueCode(actor()), ActorContext::telegram($u), -5, 'فريق');
    expect($again->linked_at->equalTo($first->linked_at))->toBeTrue(); // the same group: nothing between the two is forgotten
    $other = team()->link(team()->issueCode(actor()), ActorContext::telegram($u), -6, 'آخر');
    expect($other->linked_at->isAfter($first->linked_at))->toBeTrue()->and(TeamGroup::sole()->chat_id)->toBe(-6);
});

it('unlinks, changes settings and follows a group whose id changes', function () {
    team()->unlink(actor());
    expect(AuditLog::where('action', 'team_group.unlinked')->count())->toBe(0);

    team()->link(team()->issueCode(actor()), actor(), -5, 'فريق');
    team()->moveTo(-9, -10);
    expect(team()->get()->chat_id)->toBe(-5);
    team()->moveTo(-5, -1005);
    expect(team()->get()->chat_id)->toBe(-1005)
        ->and(team()->setStatus(TeamGroupStatus::Paused))->toBeTrue()->and(team()->setStatus(TeamGroupStatus::Paused))->toBeFalse();

    team()->updateSettings(actor(), 'en', '21:30', 6);
    expect(team()->get())->locale->toBe('en')->summary_at->toBe('21:30')->overdue_hours->toBe(6)
        ->and(AuditLog::where('action', 'team_group.settings_changed')->sole())
        ->before->toBe(['locale' => 'ar', 'summary_at' => '22:00', 'overdue_hours' => 4])->after->toBe(['locale' => 'en', 'summary_at' => '21:30', 'overdue_hours' => 6]);

    team()->unlink(actor());
    expect(team()->get())->status->toBe(TeamGroupStatus::Unlinked)->chat_id->toBeNull()->locale->toBe('en')
        ->and(team()->setStatus(TeamGroupStatus::Active))->toBeFalse()
        ->and(AuditLog::where('action', 'team_group.unlinked')->count())->toBe(1);
});
