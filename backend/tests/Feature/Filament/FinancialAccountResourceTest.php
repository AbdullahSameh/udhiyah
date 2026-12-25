<?php

declare(strict_types=1);

use App\Domain\Finance\FinancialAccount;
use App\Filament\Resources\FinancialAccounts\Pages\CreateFinancialAccount;
use App\Filament\Resources\FinancialAccounts\Pages\ListFinancialAccounts;
use App\Filament\Resources\FinancialAccounts\Pages\ViewFinancialAccount;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\Widgets\RelatedTransactions;

use function Pest\Livewire\livewire;

beforeEach(fn () => $this->actingAs(user()));

it('creates an account and refuses the same name again', function () {
    $new = ['name' => 'الخزنة', 'kind' => 'cash', 'opening_balance' => '1,500', 'opening_balance_on' => '2026-01-01'];
    livewire(CreateFinancialAccount::class)->fillForm($new)->call('create')->assertHasNoFormErrors();
    livewire(CreateFinancialAccount::class)->fillForm($new)->call('create')->assertHasFormErrors(['name']);
    livewire(CreateFinancialAccount::class)->fillForm([...$new, 'name' => 'البنك', 'opening_balance' => '-5', 'opening_balance_on' => now()->addDays(2)->toDateString()])
        ->call('create')->assertHasFormErrors(['opening_balance', 'opening_balance_on']);

    expect(FinancialAccount::sole())->name->toBe('الخزنة')->opening_balance->piasters->toBe(150_000);
});

it('shows account balances and allows a negative one', function () {
    $s = season();
    account('الخزنة', '1,000');
    payFarm(farm(), $s, '3,500');

    livewire(ListFinancialAccounts::class)->assertSee(['الخزنة', "\u{200E}-2,500 ج.م"]);
    livewire(ViewFinancialAccount::class, ['record' => account()->id])->assertSee("\u{200E}-2,500 ج.م")->assertSee('1,000 ج.م');
});

it('changes an opening balance only with a reason', function () {
    $a = account('الخزنة', '1,000');
    livewire(ViewFinancialAccount::class, ['record' => $a->id])->mountAction('setOpeningBalance')
        ->assertActionDataSet(['opening_balance' => '1,000', 'opening_balance_on' => '2026-01-01'])
        ->fillForm(['opening_balance' => '1,200'])->callMountedAction()->assertHasActionErrors(['reason'])
        ->fillForm(['reason' => 'عد غلط'])->callMountedAction()->assertHasNoActionErrors()->assertSee('1,200 ج.م');

    pay(customer(), season(), '10');
    livewire(ViewFinancialAccount::class, ['record' => $a->id])
        ->callAction('setOpeningBalance', data: ['opening_balance_on' => now()->toDateString(), 'reason' => 'x'])->assertHasNoActionErrors();
});

it('renames an account, and an inactive one takes no new money', function () {
    [$a, $b] = [account(), account('البنك')];
    season();
    livewire(ViewFinancialAccount::class, ['record' => $a->id])
        ->callAction('rename', data: ['name' => 'البنك'])->assertHasActionErrors(['name'])
        ->fillForm(['name' => 'الدرج'])->callMountedAction()->assertHasNoActionErrors()->assertSee('الدرج')
        ->callAction('deactivate')->assertHasNoActionErrors()->assertActionHidden('deactivate');

    livewire(ListTransactions::class)->callAction('recordCustomerPayment', data: ['customer_id' => customer()->id, 'amount' => '5', 'method' => 'cash', 'account_id' => $a->id])
        ->assertHasActionErrors(['account_id']);
    livewire(ViewFinancialAccount::class, ['record' => $a->id])->callAction('activate')->assertActionVisible('deactivate');
    expect($a->fresh()->is_active)->toBeTrue();
});

it('lists the transactions of an account, also transfers into it', function () {
    $s = season();
    $bank = account('البنك');
    [$in, $other] = [transfer($s, '40', account(), $bank), pay(customer(), $s, '10')];

    livewire(ViewFinancialAccount::class, ['record' => $bank->id])->assertSeeLivewire(RelatedTransactions::class);
    livewire(RelatedTransactions::class, ['record' => $bank])->assertCanSeeTableRecords([$in])->assertCanNotSeeTableRecords([$other]);
});
