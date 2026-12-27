<?php

declare(strict_types=1);

use App\Domain\Shared\ActorContext;
use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupService;
use App\Domain\Team\TeamGroupStatus;
use App\Filament\Pages\TeamGroupPage;
use Filament\Notifications\NotificationMailbox;

use function Pest\Livewire\livewire;

it('shows the link once and the steps, and lets nobody read the code afterwards', function (string $locale) {
    $this->actingAs(user()->forceFill(['locale' => $locale]));
    $this->get(TeamGroupPage::getUrl())->assertOk()->assertSee(TeamGroupPage::getNavigationLabel())->assertSee('@BotFather');

    $page = livewire(TeamGroupPage::class)->assertActionVisible('link')->assertActionHidden('unlink')->callAction('link');
    app(NotificationMailbox::class)->flush();
    $shown = json_encode(app(NotificationMailbox::class)->pull(), JSON_UNESCAPED_SLASHES);
    expect(preg_match('/startgroup=([2-9A-HJKMNP-Z]{8})/', $shown, $m))->toBe(1)
        ->and($shown)->toContain("/start@udhiyah_test_bot {$m[1]}")
        ->and(TeamGroup::sole()->code_hash)->toBe(hash('sha256', $m[1]));
    $page->assertDontSee($m[1]);
})->with(['ar', 'en']);

it('shows the group and its state, changes the settings and unlinks', function () {
    $this->actingAs($u = user());
    $service = app(TeamGroupService::class);
    $service->link($service->issueCode(actor()), ActorContext::telegram($u), -5, 'فريق الأضاحي');
    $service->setStatus(TeamGroupStatus::Paused);

    livewire(TeamGroupPage::class)->assertSee(['فريق الأضاحي', $u->name, 'متوقفة مؤقتًا'])
        ->callAction('settings', data: ['locale' => 'en', 'summary_at' => '21:30', 'overdue_hours' => '٦'])->assertHasNoActionErrors();
    livewire(TeamGroupPage::class)->callAction('settings', data: ['locale' => 'en', 'summary_at' => '21:30', 'overdue_hours' => '73'])->assertHasActionErrors(['overdue_hours']);
    livewire(TeamGroupPage::class)->callAction('settings', data: ['locale' => 'en', 'summary_at' => '25:00', 'overdue_hours' => '4'])->assertHasActionErrors(['summary_at']);
    livewire(TeamGroupPage::class)->callAction('unlink')->assertActionHidden('unlink');
    expect($service->get())->locale->toBe('en')->summary_at->toBe('21:30')->overdue_hours->toBe(6)->status->toBe(TeamGroupStatus::Unlinked);
});
