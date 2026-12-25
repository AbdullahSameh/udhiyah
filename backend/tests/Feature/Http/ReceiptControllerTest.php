<?php

declare(strict_types=1);

use App\Domain\Finance\ReceiptService;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

function receiptUrl(): string
{
    Storage::fake('receipts');
    $receipt = app(ReceiptService::class)->attach(actor(), pay(customer(), season(), '5000'), temporaryFile(jpeg()));

    return app(ReceiptService::class)->temporaryUrl($receipt->attachment);
}

it('shows a receipt to a signed-in user and never as anything but an image', function () {
    $response = $this->actingAs(user())->get(receiptUrl());

    $response->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('works under any host name, because the link holds none', function () {
    expect(receiptUrl())->toStartWith('/receipts/');
});

it('refuses a link that is unsigned, changed or older than five minutes', function () {
    $url = receiptUrl();
    $this->actingAs(user());

    $this->get(strtok($url, '?'))->assertForbidden();
    $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();
});

it('refuses a visitor and an inactive user', function () {
    $url = receiptUrl();

    $this->get($url)->assertRedirect('/admin/login');
    $this->actingAs(User::factory()->inactive()->create())->get($url)->assertForbidden();
});
