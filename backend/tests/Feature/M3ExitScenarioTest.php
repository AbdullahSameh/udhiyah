<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Receipt;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Filament\Resources\CowGroups\Pages\CreateCowGroup;
use App\Filament\Resources\CowGroups\Pages\ViewCowGroup;
use App\Filament\Resources\FarmOrders\Pages\CreateFarmOrder;
use App\Filament\Resources\FarmOrders\Pages\ViewFarmOrder;
use App\Filament\Resources\FarmOrders\RelationManagers\CowsRelationManager;
use App\Filament\Resources\Farms\Pages\CreateFarm;
use App\Filament\Resources\Farms\Pages\ViewFarm;
use App\Filament\Resources\Reservations\Pages\CreateReservation;
use App\Filament\Resources\Reservations\Pages\ViewReservation;
use App\Filament\Resources\Seasons\Pages\ListSeasons;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\Pages\ViewTransaction;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

/** What people do in a season. Every method is one thing they decide, and stands for all the taps or fields it takes. */
interface SeasonHands
{
    public function book(string $name, string $phone, string $share): void;

    /** @param array<int, string> $split amount by reservation id */
    public function payForSeveral(Customer $payer, string $total, array $split): void;

    public function pay(Reservation $r, string $amount): void;

    public function groupOf(Reservation ...$members): void;

    public function join(CowGroup $g, Reservation $r): void;

    public function assign(CowGroup $g, Cow $c): void;

    public function addFarm(string $name, string $owner): void;

    public function farmPrice(Farm $f, string $price, ?string $reason = null): void;

    public function order(Farm $f, int $count): void;

    public function registerCow(FarmOrder $o): void;

    public function weigh(Cow $c, string $kg): void;

    public function seasonPrices(string $price, string $fee): void;

    public function cancel(Reservation $r): void;

    public function keep(Reservation $r, string $amount): void;

    public function refund(Reservation $r, string $amount): void;

    public function payFarm(FarmOrder $o, string $amount): void;

    public function correct(FinancialTransaction $tx, string $amount): void;

    public function spend(string $category, string $amount, string $purpose): void;

    public function transfer(string $amount): void;
}

/** Only messages and buttons. */
final class ByTelegram implements SeasonHands
{
    private const array CATEGORIES = ['slaughtering' => 'الذبح', 'other' => 'مصروف آخر'];

    public function __construct(private User $u) {}

    /** A step with * is a button, any other one is typed. */
    private function do(string ...$steps): void
    {
        foreach ([...$steps, '*تأكيد'] as $step) {
            str_starts_with($step, '*') ? taps($this->u, substr($step, 1)) : says($this->u, $step);
        }
        expect(lastMessage($this->u))->toContain('تم الحفظ');
    }

    public function book(string $name, string $phone, string $share): void
    {
        $this->do("{$name} {$phone} حجز {$share}");
    }

    public function payForSeveral(Customer $payer, string $total, array $split): void
    {
        $steps = [];
        foreach ($split as $id => $amount) {
            array_push($steps, Reservation::findOrFail($id)->reference, $amount);
        }
        array_pop($steps);
        $this->do($payer->reference, '*دفعة واردة', $total, '*نقدي', '*الخزنة', '*تعديل', '*توزيع المبلغ', '*تقسيم المبلغ', ...$steps, ...['*كل الباقي']);
    }

    public function pay(Reservation $r, string $amount): void
    {
        sendsPhoto($this->u, jpeg($r->reference), "{$r->customer->name} {$r->customer->primaryPhone->local()} دفع {$amount} كاش");
        $this->do('*الخزنة');
    }

    public function groupOf(Reservation ...$members): void
    {
        $this->do('/menu', '*المجموعات', '*مجموعة جديدة');
        foreach ($members as $r) {
            $this->join(CowGroup::sole(), $r);
        }
    }

    public function join(CowGroup $g, Reservation $r): void
    {
        $this->do($g->reference, '*إضافة حجز إلى مجموعة', "*{$r->reference}");
    }

    public function assign(CowGroup $g, Cow $c): void
    {
        $this->do($g->reference, '*تخصيص بقرة', "*{$c->reference}");
    }

    public function addFarm(string $name, string $owner): void
    {
        $this->do('/menu', '*المزارع', '*مزرعة جديدة', $name, $owner);
    }

    public function farmPrice(Farm $f, string $price, ?string $reason = null): void
    {
        $this->do('/menu', '*المزارع', "*{$f->name}", '*سعر المزرعة للكيلو', $price, ...($reason === null ? [] : [$reason]));
    }

    public function order(Farm $f, int $count): void
    {
        $this->do('/menu', '*المزارع', "*{$f->name}", '*اتفاق جديد مع مزرعة', (string) $count);
    }

    public function registerCow(FarmOrder $o): void
    {
        $this->do($o->reference, '*تسجيل بقرة');
    }

    public function weigh(Cow $c, string $kg): void
    {
        $this->do($c->reference, '*تسجيل الوزن', "{$kg} كيلو");
    }

    public function seasonPrices(string $price, string $fee): void
    {
        $this->do('/menu', '*أسعار الموسم', '*سعر البيع للكيلو', $price);
        $this->do('/menu', '*أسعار الموسم', '*رسوم الذبح للبقرة', $fee);
    }

    public function cancel(Reservation $r): void
    {
        $this->do($r->reference, '*إلغاء الحجز', 'اعتذر');
    }

    public function keep(Reservation $r, string $amount): void
    {
        $this->do($r->reference, '*تحديد المبلغ المحتفظ به', $amount, 'مصاريف');
    }

    public function refund(Reservation $r, string $amount): void
    {
        $this->do($r->reference, '*رد مبلغ', $amount, '*نقدي', '*الخزنة', 'رد الباقي');
    }

    public function payFarm(FarmOrder $o, string $amount): void
    {
        $this->do($o->reference, '*دفعة لمزرعة', $amount, '*نقدي', '*الخزنة');
    }

    public function correct(FinancialTransaction $tx, string $amount): void
    {
        $this->do($tx->reference, '*تصحيح معاملة', 'المزرعة ردت 900', '*تعديل', '*المبلغ', $amount);
    }

    public function spend(string $category, string $amount, string $purpose): void
    {
        $this->do('/menu', '*مصروف', '*'.self::CATEGORIES[$category], $amount, '*نقدي', '*الخزنة', $purpose);
    }

    public function transfer(string $amount): void
    {
        $this->do('/menu', '*تحويل بين الحسابات', '*الخزنة', '*البنك', $amount);
    }
}

/** Only the pages of the panel. */
final class ByPanel implements SeasonHands
{
    /** @return array<string, mixed> */
    private function cash(string $amount): array
    {
        return ['amount' => $amount, 'method' => 'cash', 'account_id' => FinancialAccount::firstWhere('name', 'الخزنة')->id];
    }

    public function book(string $name, string $phone, string $share): void
    {
        livewire(CreateReservation::class)
            ->callAction(TestAction::make('createOption')->schemaComponent('customer_id'), data: ['name' => $name, 'phone' => $phone])->assertHasNoActionErrors()
            ->fillForm(['share' => $share])->call('create')->assertHasNoFormErrors();
    }

    public function payForSeveral(Customer $payer, string $total, array $split): void
    {
        livewire(ListTransactions::class)->callAction('recordCustomerPayment', data: [...$this->cash($total), 'customer_id' => $payer->id,
            'allocations' => array_map(fn (int $id, string $amount) => ['reservation_id' => $id, 'amount' => $amount], array_keys($split), $split)])->assertHasNoActionErrors();
    }

    public function pay(Reservation $r, string $amount): void
    {
        livewire(ViewReservation::class, ['record' => $r->id])->callAction('recordPayment', data: [...$this->cash($amount), 'allocations' => [['reservation_id' => $r->id, 'amount' => null]],
            'receipt' => UploadedFile::fake()->createWithContent('r.jpg', jpeg($r->reference))])->assertHasNoActionErrors();
    }

    public function groupOf(Reservation ...$members): void
    {
        livewire(CreateCowGroup::class)->call('create')->assertHasNoFormErrors();
        foreach ($members as $r) {
            $this->join(CowGroup::sole(), $r);
        }
    }

    public function join(CowGroup $g, Reservation $r): void
    {
        livewire(ViewCowGroup::class, ['record' => $g->id])->callAction('addMember', data: ['reservation_id' => $r->id])->assertHasNoActionErrors();
    }

    public function assign(CowGroup $g, Cow $c): void
    {
        livewire(ViewCowGroup::class, ['record' => $g->id])->callAction('assignCow', data: ['cow_id' => $c->id])->assertHasNoActionErrors();
    }

    public function addFarm(string $name, string $owner): void
    {
        livewire(CreateFarm::class)->callAction(TestAction::make('createOption')->schemaComponent('farm_owner_id'), data: ['name' => $owner])->assertHasNoActionErrors()
            ->fillForm(['name' => $name])->call('create')->assertHasNoFormErrors();
    }

    public function farmPrice(Farm $f, string $price, ?string $reason = null): void
    {
        livewire(ViewFarm::class, ['record' => $f->id])->callAction('setSeasonPrice', data: ['season_id' => Season::sole()->id, 'price' => $price, 'reason' => $reason])->assertHasNoActionErrors();
    }

    public function order(Farm $f, int $count): void
    {
        livewire(CreateFarmOrder::class)->fillForm(['farm_id' => $f->id, 'agreed_count' => (string) $count])->call('create')->assertHasNoFormErrors();
    }

    public function registerCow(FarmOrder $o): void
    {
        livewire(ViewFarmOrder::class, ['record' => $o->id])->callAction('registerCow')->assertHasNoActionErrors();
    }

    public function weigh(Cow $c, string $kg): void
    {
        livewire(CowsRelationManager::class, ['ownerRecord' => $c->order, 'pageClass' => ViewFarmOrder::class])
            ->callAction(TestAction::make('recordWeight')->table($c), data: ['weight' => $kg])->assertHasNoActionErrors();
    }

    public function seasonPrices(string $price, string $fee): void
    {
        livewire(ListSeasons::class)->callAction(TestAction::make('setSellingPrice')->table(Season::sole()), data: ['price' => $price])->assertHasNoActionErrors();
        livewire(ListSeasons::class)->callAction(TestAction::make('setSlaughterFee')->table(Season::sole()), data: ['fee' => $fee])->assertHasNoActionErrors();
    }

    public function cancel(Reservation $r): void
    {
        livewire(ViewReservation::class, ['record' => $r->id])->callAction('cancel', data: ['reason' => 'اعتذر'])->assertHasNoActionErrors();
    }

    public function keep(Reservation $r, string $amount): void
    {
        livewire(ViewReservation::class, ['record' => $r->id])->callAction('setKeptAmount', data: ['amount' => $amount, 'reason' => 'مصاريف'])->assertHasNoActionErrors();
    }

    public function refund(Reservation $r, string $amount): void
    {
        livewire(ViewReservation::class, ['record' => $r->id])->callAction('refund', data: [...$this->cash($amount), 'purpose' => 'رد الباقي'])->assertHasNoActionErrors();
    }

    public function payFarm(FarmOrder $o, string $amount): void
    {
        livewire(ViewFarmOrder::class, ['record' => $o->id])->callAction('payFarm', data: [...$this->cash($amount), 'allocations' => [['target' => "order:{$o->id}", 'amount' => $amount]]])->assertHasNoActionErrors();
    }

    public function correct(FinancialTransaction $tx, string $amount): void
    {
        livewire(ViewTransaction::class, ['record' => $tx->id])->callAction('correct', data: ['amount' => $amount, 'reason' => 'المزرعة ردت 900',
            'allocations' => [['target' => "order:{$tx->activeAllocations()->sole()->farm_order_id}", 'amount' => $amount]]])->assertHasNoActionErrors();
    }

    public function spend(string $category, string $amount, string $purpose): void
    {
        livewire(ListTransactions::class)->callAction('recordExpense', data: [...$this->cash($amount), 'category' => $category, 'purpose' => $purpose])->assertHasNoActionErrors();
    }

    public function transfer(string $amount): void
    {
        livewire(ListTransactions::class)->callAction('transfer', data: ['amount' => $amount, 'account_id' => FinancialAccount::firstWhere('name', 'الخزنة')->id,
            'to_account_id' => FinancialAccount::firstWhere('name', 'البنك')->id])->assertHasNoActionErrors();
    }
}

it('runs a whole season with one tool alone and ends with the same figures (AC-29, AC-30)', function (string $tool) {
    fakeTelegram();
    Storage::fake('receipts');
    [account('الخزنة', '1,000'), account('البنك', '500')];
    $s = season();
    $u = linkedUser();
    $this->actingAs($u);
    $do = $tool === 'telegram' ? new ByTelegram($u) : new ByPanel;
    $of = fn (string $name): Reservation => Reservation::whereRelation('customer', 'name', $name)->sole();
    $last = fn (): FinancialTransaction => FinancialTransaction::query()->orderByDesc('id')->firstOrFail();

    foreach ([['أحمد', '01112345678', '1/2'], ['محمود', '01012345678', '1/4'], ['محمد', '01212345678', '1/4']] as $booking) {
        $do->book(...$booking);
    }
    [$a, $b, $c] = [$of('أحمد'), $of('محمود'), $of('محمد')];
    $do->payForSeveral($a->customer, '30,000', [$a->id => '15,000', $b->id => '5,000', $c->id => '10,000']);
    expect(balances()->reservationNetPaid($c)->piasters)->toBe(1_000_000);

    $do->groupOf($a, $b, $c);
    $do->addFarm('مزرعة النور', 'سعيد');
    $do->farmPrice(Farm::sole(), '197');
    $do->order(Farm::sole(), 1);
    $o = FarmOrder::sole();
    $do->registerCow($o);
    $do->assign(CowGroup::sole(), Cow::sole());
    $do->weigh(Cow::sole(), '450');
    $do->seasonPrices('200', '5,000');
    expect(balances()->reservation($a->fresh())->remaining()?->piasters)->toBe(3_250_000);

    $do->cancel($c);
    $do->keep($c->fresh(), '1,250');
    $do->refund($c->fresh(), '8,750');
    $do->book('علي', '01512345678', '1/4');
    $do->join(CowGroup::sole(), $of('علي'));
    $do->pay($of('علي'), '23,750');

    $do->payFarm($o, '50,000');
    $do->payFarm($o, '38,650');
    $second = $last();
    expect(balances()->farmOrder($o->fresh())->balance()?->isZero())->toBeTrue();
    $do->farmPrice(Farm::sole(), '195', 'خطأ في السعر');
    expect(balances()->farmOrder($o->fresh())->overpaid()?->piasters)->toBe(90_000);
    $do->correct($second, '37,750');

    $do->spend('slaughtering', '4,000', 'الجزار');
    $do->spend('other', '600', 'نقل');
    $do->transfer('10,000');
    $do->pay($a->fresh(), '32,500');
    $do->pay($b->fresh(), '18,750');

    expectSettled($s);
    expect(Receipt::count())->toBe(3)
        ->and(balances()->accounts(FinancialAccount::pluck('id')->all()))->toHaveCount(2)
        ->and(Http::recorded(fn (Request $r) => ! str_starts_with($r->url(), 'https://api.telegram.org/'))->count())->toBe(0)
        ->and(FinancialTransaction::whereNotNull('source_draft_id')->count())->toBe($tool === 'telegram' ? FinancialTransaction::count() : 0);
    if ($tool === 'telegram') {
        says($u, '/reports');
        taps($u, 'نتيجة الموسم');
        expect(lastMessage($u))->toContain('2,250', '5,000', '4,000', '1,250', '600');
        taps($u, 'التقارير');
        taps($u, 'التدفق النقدي');
        taps($u, 'الموسم كله');
        expect(lastMessage($u))->toContain('3,900');
    }
})->with(['telegram', 'panel']);
