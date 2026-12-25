<?php

declare(strict_types=1);

use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupCowAssignment;
use App\Domain\Groups\GroupMember;
use App\Filament\Resources\CowGroups\Pages\CreateCowGroup;
use App\Filament\Resources\CowGroups\Pages\ViewCowGroup;
use App\Filament\Resources\CowGroups\RelationManagers\MembersRelationManager;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

it('shows a capacity error instead of adding a member to a full group', function () {
    $this->actingAs(user());
    $s = season();
    $g = group($s);
    addMembers($g, [reservation($s, customer(), '1/1')]);
    $extra = reservation($s, customer('01012345678'), '1/4');
    livewire(ViewCowGroup::class, ['record' => $g->id])->callAction('addMember', data: ['reservation_id' => $extra->id])->assertNotified();
    expect(GroupMember::where('group_id', $g->id)->count())->toBe(1);
});
it('adds, moves and removes members', function () {
    $this->actingAs(user());
    $s = season();
    [$g, $other] = [group($s), group($s)];
    $r = reservation($s, customer());
    livewire(ViewCowGroup::class, ['record' => $g->id])->callAction('addMember', data: ['reservation_id' => $r->id])->assertHasNoActionErrors()->assertSee('3/4');
    $members = fn (CowGroup $of) => livewire(MembersRelationManager::class, ['ownerRecord' => $of, 'pageClass' => ViewCowGroup::class]);
    $members($g)->callAction(TestAction::make('moveMember')->table($r->fresh()->activeMembership), data: ['group_id' => $other->id, 'reason' => 'نقل'])->assertHasNoActionErrors();
    expect($r->fresh()->activeMembership->group_id)->toBe($other->id);
    $members($other)->callAction(TestAction::make('removeMember')->table($r->fresh()->activeMembership), data: ['reason' => 'خرج'])->assertHasNoActionErrors();
    expect($r->fresh()->activeMembership)->toBeNull();
});
it('assigns, replaces and takes away the cow, and shows where the money goes', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200', feeEgp: '5000');
    $o = farmOrder($s);
    [$c1, $c2] = [cow($o, '450', 'A-1'), cow($o, '460', 'A-2')];
    $g = group($s);
    addMembers($g, [reservation($s, customer(), '3/4')]);
    livewire(ViewCowGroup::class, ['record' => $g->id])
        ->callAction('assignCow', data: ['cow_id' => $c1->id])->assertHasNoActionErrors()
        ->assertSee($c1->reference)->assertSee('67,500')->assertSee('22,500')->assertSee('3,750')->assertSee('1,250')
        ->callAction('assignCow', data: ['cow_id' => $c2->id, 'reason' => ''])->assertHasActionErrors(['reason'])
        ->fillForm(['reason' => 'تبديل'])->callMountedAction()->assertHasNoActionErrors()->assertSee($c2->reference)
        ->callAction('unassignCow', data: ['reason' => 'اتغيرت'])->assertHasNoActionErrors()
        ->assertActionHidden('unassignCow')
        ->callAction('closeGroup', data: ['reason' => 'اكتملت'])->assertActionHidden('addMember')->assertActionHidden('assignCow')
        ->callAction('reopenGroup', data: ['reason' => 'بديل'])->assertActionVisible('addMember');
    expect(GroupCowAssignment::count())->toBe(2)->and($g->fresh()->activeCow)->toBeNull();
});
it('creates a group before any cow exists', function () {
    $this->actingAs(user());
    $s = season();
    livewire(CreateCowGroup::class)->assertFormSet(['season_id' => $s->id])->call('create')->assertHasNoFormErrors();
    expect(CowGroup::sole()->season_id)->toBe($s->id);
});
