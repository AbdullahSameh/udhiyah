<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Finance\Attachment;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\Exceptions\InvalidReceiptFile;
use App\Domain\Finance\Exceptions\ReceiptAlreadyUsed;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Movement;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\Receipt;
use App\Domain\Finance\ReceiptService;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Exceptions\SeasonClosed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake('receipts'));

function storedFiles(): array
{
    return Storage::disk('receipts')->allFiles();
}

it('stores a receipt privately and links it', function () {
    $tx = pay(customer(), season(), '5000');

    $receipt = app(ReceiptService::class)->attach(actor(), $tx, temporaryFile(jpeg()));

    expect($receipt->attachment)->mime->toBe('image/jpeg')->sha256->toHaveLength(64)->path->toMatch('#^\d{4}/\d{2}/[0-9a-z]{26}\.jpg$#i')
        ->and($tx->receipts()->sole()->id)->toBe($receipt->id)
        ->and(AuditLog::where('action', 'receipt.attached')->sole()->entity_id)->toBe($tx->id);
    Storage::disk('receipts')->assertExists($receipt->attachment->path);
});

it('accepts PNG, WebP and PDF', function (string $contents, string $extension) {
    $receipt = app(ReceiptService::class)->attach(actor(), pay(customer(), season(), '5000'), temporaryFile($contents));

    expect($receipt->attachment->path)->toEndWith(".{$extension}");
})->with([
    'png' => [fn () => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'png'],
    'webp' => [fn () => base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA'), 'webp'],
    'pdf' => ["%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF", 'pdf'],
]);

it('judges a file by its content, not its name', function (Closure $write) {
    $path = sys_get_temp_dir().'/'.uniqid().'.jpg';
    $write($path);
    $tx = pay(customer(), season(), '5000');

    expect(fn () => app(ReceiptService::class)->attach(actor(), $tx, $path))->toThrow(InvalidReceiptFile::class)
        ->and(storedFiles())->toBe([])->and(Attachment::count())->toBe(0);
    @unlink($path);
})->with([
    'HTML' => [fn (string $p) => file_put_contents($p, '<html><script>alert(1)</script></html>')],
    'PHP' => [fn (string $p) => file_put_contents($p, '<?php echo 1;')],
    'SVG' => [fn (string $p) => file_put_contents($p, '<svg xmlns="http://www.w3.org/2000/svg"></svg>')],
    'an empty file' => [fn (string $p) => touch($p)],
    'a missing file' => [fn (string $p) => null],
    'one byte over 10 MB' => [function (string $p) {
        copy(temporaryFile(jpeg()), $p);
        $file = fopen($p, 'r+');
        ftruncate($file, 10 * 1024 * 1024 + 1);
        fclose($file);
    }],
]);

it('accepts exactly 10 MB', function () {
    $path = temporaryFile(jpeg());
    $file = fopen($path, 'r+');
    ftruncate($file, 10 * 1024 * 1024);
    fclose($file);

    expect(app(ReceiptService::class)->attach(actor(), pay(customer(), season(), '5000'), $path)->attachment->size)->toBe(10_485_760);
});

it('warns when the same file is already a receipt of another payment', function () {
    $s = season();
    $c = customer();
    [$a, $b] = [pay($c, $s, '5000'), pay($c, $s, '6000')];
    $svc = app(ReceiptService::class);
    $file = temporaryFile(jpeg());
    $svc->attach(actor(), $a, $file);

    expect(fn () => $svc->attach(actor(), $b, $file))->toThrow(fn (ReceiptAlreadyUsed $e) => expect($e->context()['references'])->toBe($a->reference))
        ->and($svc->attach(actor(), $b, $file, true)->transaction_id)->toBe($b->id);
});

it('asks about a used receipt whatever the customer, amount, method and date are (AC-61)', function () {
    $s = season();
    $svc = app(ReceiptService::class);
    $file = temporaryFile(jpeg());
    $first = pay(customer(), $s, '5000');
    $svc->attach(actor(), $first, $file);
    $other = new CustomerPaymentData($s, customer('01012345678'), new Movement(egp('800'), account(), PaymentMethod::InstaPay, BusinessDate::today()->subDay()));
    // Accepting a possible duplicate says nothing about the receipt.
    $save = fn (bool $sameReceipt) => $svc->postWithReceipt(
        fn () => app(PaymentService::class)->postCustomerPayment(actor(), $other, 'k', acceptDuplicate: true), actor(), $file, $sameReceipt);

    expect(fn () => $save(false))->toThrow(fn (ReceiptAlreadyUsed $e) => expect($e->context()['references'])->toBe($first->reference))
        ->and(FinancialTransaction::count())->toBe(1)
        ->and($save(true)->receipts)->toHaveCount(1);
});

it('adds nothing when the same file is attached to the same payment again', function () {
    $tx = pay(customer(), season(), '5000');
    $svc = app(ReceiptService::class);
    $file = temporaryFile(jpeg());
    $first = $svc->attach(actor(), $tx, $file);

    expect($svc->attach(actor(), $tx, $file)->id)->toBe($first->id)
        ->and(Receipt::count())->toBe(1)->and(storedFiles())->toHaveCount(1);
});

it('leaves no file behind when saving fails', function () {
    $tx = pay(customer(), season(), '5000');
    Receipt::creating(fn () => throw new RuntimeException('database down'));

    expect(fn () => app(ReceiptService::class)->attach(actor(), $tx, temporaryFile(jpeg())))->toThrow(RuntimeException::class, 'database down')
        ->and(storedFiles())->toBe([])->and(Attachment::count())->toBe(0);
});

it('leaves no file behind when a surrounding transaction fails later', function () {
    $tx = pay(customer(), season(), '5000');

    expect(fn () => DB::transaction(function () use ($tx) {
        app(ReceiptService::class)->attach(actor(), $tx, temporaryFile(jpeg()));
        throw new RuntimeException('late');
    }))->toThrow(RuntimeException::class, 'late')->and(storedFiles())->toBe([]);
});

it('gives a corrected payment the receipts of the original', function () {
    $s = season();
    $c = customer();
    $tx = pay($c, $s, '5000');
    $svc = app(ReceiptService::class);
    $file = temporaryFile(jpeg());
    $receipt = $svc->attach(actor(), $tx, $file);

    $new = app(CorrectionService::class)->correct(actor(), $tx, new CustomerPaymentData($s, $c, move('3000')), 'رقم غلط', 'k');

    expect($new->receipts()->sole()->attachment_id)->toBe($receipt->attachment_id)
        ->and($svc->attach(actor(), $new, $file)->attachment_id)->toBe($receipt->attachment_id)   // the reversed original doesn't count as another payment
        ->and(storedFiles())->toHaveCount(1);
});

it('never changes a receipt, and refuses one in a closed season', function () {
    $s = season();
    $tx = pay(customer(), $s, '5000');
    $receipt = app(ReceiptService::class)->attach(actor(), $tx, temporaryFile(jpeg()));
    app(SeasonService::class)->close(actor(), $s, 'انتهى');

    expect(fn () => app(ReceiptService::class)->attach(actor(), $tx, temporaryFile(jpeg('2'))))->toThrow(SeasonClosed::class)
        ->and(fn () => DB::transaction(fn () => DB::table('receipts')->where('id', $receipt->id)->delete()))->toThrow(PDOException::class, 'UD020');
});

it('saves a payment and its receipt together or not at all', function () {
    $s = season();
    $c = customer();
    $svc = app(ReceiptService::class);
    $post = fn (string $egp) => fn () => pay($c, $s, $egp);

    expect(fn () => $svc->postWithReceipt($post('10'), actor(), temporaryFile('text')))->toThrow(InvalidReceiptFile::class)
        ->and(FinancialTransaction::count())->toBe(0)
        ->and($svc->postWithReceipt($post('10'), actor(), temporaryFile(jpeg()))->receipts)->toHaveCount(1)
        ->and(fn () => $svc->postWithReceipt($post('20'), actor(), temporaryFile(jpeg())))->toThrow(ReceiptAlreadyUsed::class)
        ->and($svc->postWithReceipt($post('30'), actor(), temporaryFile(jpeg()), true)->receipts)->toHaveCount(1)
        ->and($svc->postWithReceipt($post('40'), actor(), null)->receipts)->toHaveCount(0)
        ->and(FinancialTransaction::count())->toBe(3);
});

it('keeps a stored file apart until it is linked, and then asks once about reuse (AC-61)', function () {
    $svc = app(ReceiptService::class);
    $s = season();
    [$x, $y] = [pay(customer(), $s, '5000'), pay(customer('01012345678'), $s, '700')];
    $file = $svc->store(actor(), temporaryFile(jpeg()));
    expect(Receipt::count())->toBe(0);
    $svc->attachStored(actor(), $x, $file);

    expect($svc->attachStored(actor(), $x, $file)->transaction_id)->toBe($x->id)->and(Receipt::count())->toBe(1)
        ->and(fn () => $svc->attachStored(actor(), $y, $file))->toThrow(ReceiptAlreadyUsed::class)
        ->and($svc->attachStored(actor(), $y, $file, true)->transaction_id)->toBe($y->id);
});

it('stores only real photos and PDFs', function () {
    expect(fn () => app(ReceiptService::class)->store(actor(), temporaryFile('<html></html>')))->toThrow(InvalidReceiptFile::class)
        ->and(storedFiles())->toBe([])->and(Attachment::count())->toBe(0);
});
