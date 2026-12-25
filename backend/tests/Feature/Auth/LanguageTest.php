<?php

declare(strict_types=1);

use App\Http\Middleware\SetLocale;
use App\Models\User;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

it('opens in Arabic, right to left', fn () => $this->get('/admin/login')->assertSee('lang="ar"', false)->assertSee('dir="rtl"', false));
it('switches language for one user only and remembers it (D-31, AC-55)', function () {
    [$a, $b] = [user(), user()];
    $this->actingAs($a)->post('/locale', ['locale' => 'en'])->assertRedirect();
    expect($a->fresh()->locale)->toBe('en')->and($b->fresh()->locale)->toBe('ar');
    $this->actingAs($a->fresh())->get('/admin')->assertSee('dir="ltr"', false);
    $this->actingAs($b->fresh())->get('/admin')->assertSee('dir="rtl"', false);
    $this->actingAs($b)->post('/locale', ['locale' => 'fr'])->assertSessionHasErrors('locale');
});

it('keeps the language on Livewire requests', function () {
    expect(Livewire::getPersistentMiddleware())->toContain(SetLocale::class);
});

it('offers the other language in the user menu', function () {
    $this->actingAs(user())->get('/admin')->assertSee('English')->assertDontSee('العربية');
    $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/admin')->assertSee('العربية');
});

it('shows the headings of the side menu in the language of the user, in the same order', function (string $locale, array $headings, array $others) {
    $this->actingAs(User::factory()->create(['locale' => $locale]))->get('/admin')
        ->assertSeeTextInOrder($headings)->assertDontSeeText($others[0])->assertDontSeeText($others[1]);
})->with([
    'Arabic' => ['ar', ['الأموال', 'التقارير'], ['Money', 'Reports']],
    'English' => ['en', ['Money', 'Reports'], ['الأموال', 'التقارير']],
]);

it('asks a guest to sign in before changing the language', function () {
    $this->post('/locale', ['locale' => 'en'])->assertRedirect('/admin/login');
});

it('stores no language other than Arabic or English', function () {
    expect(fn () => User::factory()->create(['locale' => 'fr']))->toThrow(QueryException::class, 'users_locale_check');
});
