<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftType;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\ReceiptService;
use App\Domain\Groups\GroupAllocationService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/** One of everything, with every kind of value filled in. */
function fullSeason(): void
{
    Storage::fake('receipts');
    $s = season(priceEgp: '200', feeEgp: '5000');
    $o = farmOrder($s, priceEgp: '197');
    $c = cow($o, '450', 'A-1');
    $g = group($s);
    addMembers($g, [reservation($s, customer(secondPhone: '01012345678'), '1/4', 'مستفيد')]);
    assignCow($g, $c);
    app(GroupAllocationService::class)->assignCow(actor(), $g, cow($o), replace: true, reason: 'تبديل');
    app(FarmService::class)->addInstallment(actor(), $o);
    $r = reservation($s, customer('01212345678'));
    $tx = pay($r->customer, $s, '500', [[$r, '400']]);
    app(ReceiptService::class)->attach(actor(), $tx, temporaryFile(jpeg()));
    payFarm($o->farm, $s, '300', [[$o, '200']]);
    draft(DraftType::CustomerPayment, ['payer' => $r->customer_id, 'amount' => '700', 'method' => 'cash']);
}

/** @return list<string> every action the code writes to the log */
function auditActions(): array
{
    $written = collect(File::allFiles(app_path('Domain')))->merge(File::allFiles(app_path('Telegram')))
        ->flatMap(fn ($f) => preg_match_all('/->record(?:System)?\([^;]*;/', $f->getContents(), $m) ? $m[0] : [])
        ->flatMap(fn (string $call) => preg_match_all("/'([a-z_]+\.[a-z_]+)'/", $call, $m) ? $m[1] : []);
    $details = collect(File::allFiles(app_path('Domain')))->flatMap(fn ($f) => preg_match_all("/details->save\(\\\$actor, '(\w+)'/", $f->getContents(), $m) ? $m[1] : []);

    return $written->merge($details->map(fn (string $entity) => "{$entity}.details_changed"))->merge(['season.selling_price_set', 'season.slaughter_fee_set'])->unique()->sort()->values()->all();
}
