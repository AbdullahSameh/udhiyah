<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\PhonesRelationManager;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

it('normalizes phones and reports duplicates on the field (AC-11)', function () {
    $this->actingAs(user());
    customer('01112345678');
    livewire(CreateCustomer::class)->fillForm(['name' => 'آخر', 'phone' => '+20 111 234 5678'])->call('create')->assertHasFormErrors(['phone']);
    livewire(CreateCustomer::class)->fillForm(['name' => 'جديد', 'phone' => '010 1234 5678'])->call('create')->assertHasNoFormErrors();
    expect(CustomerPhone::where('phone_e164', '+201012345678')->exists())->toBeTrue();
});
it('finds a customer by a secondary number in any format (AC-13)', function () {
    $this->actingAs(user());
    $c = customer('01112345678', secondPhone: '01012345678');
    livewire(ListCustomers::class)->searchTable('٠١٠ ١٢٣٤ ٥٦٧٨')->assertCanSeeTableRecords([$c]);
});
it('finds a customer by reference, or by a name spelled another way', function () {
    $this->actingAs(user());
    $a = customer('01112345678', 'أحمد فاطمة');
    $b = customer('01012345678', 'محمود');
    foreach (['احمد فاطمه', $a->reference] as $term) {
        livewire(ListCustomers::class)->searchTable($term)->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b]);
    }
    livewire(ListCustomers::class)->searchTable('100%_')->assertCanNotSeeTableRecords([$a, $b]);
});
it('reports the second number on its own field', function () {
    $this->actingAs(user());
    customer('01112345678');
    $form = fn (string $second) => livewire(CreateCustomer::class)->fillForm(['name' => 'جديد', 'phone' => '01012345678', 'second_phone' => $second])->call('create');
    $form('0111')->assertHasFormErrors(['second_phone'])->assertHasNoFormErrors(['phone']);
    $form('01112345678')->assertHasFormErrors(['second_phone'])->assertHasNoFormErrors(['phone']);
    expect(Customer::count())->toBe(1);
});
it('renames, adds, promotes and releases numbers through explicit actions', function () {
    $this->actingAs(user());
    $c = customer('01112345678');
    livewire(ViewCustomer::class, ['record' => $c->id])
        ->callAction('rename', data: ['name' => 'أحمد علي', 'reason' => ''])->assertHasActionErrors(['reason'])
        ->fillForm(['reason' => 'تصحيح'])->callMountedAction()->assertHasNoActionErrors()->assertSee('أحمد علي')
        ->callAction('addPhone', data: ['phone' => '0111'])->assertHasActionErrors(['phone'])
        ->fillForm(['phone' => '01012345678'])->callMountedAction()->assertHasNoActionErrors()
        ->assertActionHidden('addPhone');
    $phones = fn () => livewire(PhonesRelationManager::class, ['ownerRecord' => $c->fresh(), 'pageClass' => ViewCustomer::class]);
    [$first, $second] = $c->phones()->orderBy('id')->get()->all();
    $phones()->callAction(TestAction::make('setPrimary')->table($second))
        ->callAction(TestAction::make('releasePhone')->table($first), data: ['reason' => 'اتغير'])->assertHasNoActionErrors()
        ->assertActionHidden(TestAction::make('releasePhone')->table($second));
    expect($c->fresh())->name->toBe('أحمد علي')->primaryPhone->phone_e164->toBe('+201012345678')->and($c->phones()->count())->toBe(1);
});
