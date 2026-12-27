<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\Exceptions\InvalidReceiptFile;
use App\Domain\Finance\Exceptions\ReceiptAlreadyUsed;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Transactions;
use Closure;
use finfo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/** Photos and PDFs that prove a transaction. They are evidence only and never change an amount. */
final readonly class ReceiptService
{
    public const string DISK = 'receipts';

    public const int MAX_BYTES = 10 * 1024 * 1024;

    public const int LINK_MINUTES = 5;

    /** Accepted types, with the extension to store and the kind. */
    public const array TYPES = [
        'image/jpeg' => ['jpg', 'image'],
        'image/png' => ['png', 'image'],
        'image/webp' => ['webp', 'image'],
        'application/pdf' => ['pdf', 'document'],
    ];

    public function __construct(private AuditService $audit) {}

    /**
     * Saves money and its receipt together: a refused receipt leaves no payment behind.
     *
     * @param  Closure(): FinancialTransaction  $post
     */
    public function postWithReceipt(Closure $post, ActorContext $actor, ?string $temporaryPath, bool $acceptDuplicate = false): FinancialTransaction
    {
        return Transactions::run(function () use ($post, $actor, $temporaryPath, $acceptDuplicate): FinancialTransaction {
            $tx = $post();
            if ($temporaryPath !== null) {
                $this->attach($actor, $tx, $temporaryPath, $acceptDuplicate);
            }

            return $tx;
        });
    }

    /** The same file on another payment needs $acceptDuplicate. On the same payment it adds nothing. */
    public function attach(ActorContext $actor, FinancialTransaction $tx, string $temporaryPath, bool $acceptDuplicate = false): Receipt
    {
        $actor->assertActive();
        $mime = $this->type($temporaryPath);
        $sha256 = (string) hash_file('sha256', $temporaryPath);

        return Transactions::run(fn (): Receipt => $this->existing($tx, $sha256, $acceptDuplicate)
            ?? $this->link($actor, $tx, $this->save($actor, $temporaryPath, $mime, $sha256)));
    }

    /** Keeps a file until it is known which transaction it proves. It is linked with attachStored(). */
    public function store(ActorContext $actor, string $temporaryPath): Attachment
    {
        $actor->assertActive();
        $mime = $this->type($temporaryPath);

        return Transactions::run(fn (): Attachment => $this->save($actor, $temporaryPath, $mime, (string) hash_file('sha256', $temporaryPath)));
    }

    /** Deletes a file that turned out to belong to nothing. One that proves a transaction stays. */
    public function discard(ActorContext $actor, Attachment $attachment): void
    {
        $actor->assertActive();
        Transactions::run(function () use ($attachment): void {
            $attachment = Attachment::query()->lockForUpdate()->find($attachment->id);
            if ($attachment === null || Receipt::query()->where('attachment_id', $attachment->id)->exists()) {
                return;
            }
            $attachment->delete();
            DB::afterCommit(fn () => Storage::disk($attachment->disk)->delete($attachment->path));
        });
    }

    /** The same rules as attach(), for a file that is already stored. */
    public function attachStored(ActorContext $actor, FinancialTransaction $tx, Attachment $attachment, bool $acceptDuplicate = false): Receipt
    {
        $actor->assertActive();

        return Transactions::run(fn (): Receipt => $this->existing($tx, $attachment->sha256, $acceptDuplicate) ?? $this->link($actor, $tx, $attachment));
    }

    /** @internal Only for CorrectionService: what proved the original also proves its replacement. */
    public function copy(ActorContext $actor, FinancialTransaction $from, FinancialTransaction $to): void
    {
        Receipt::query()->with('attachment')->where('transaction_id', $from->id)->orderBy('id')->get()
            ->each(fn (Receipt $receipt) => $this->link($actor, $to, $receipt->attachment));
    }

    /** A link without a host name, good for a few minutes. Opening it still needs an active, signed-in user. */
    public function temporaryUrl(Attachment $attachment): string
    {
        return URL::temporarySignedRoute('receipts.show', now()->addMinutes(self::LINK_MINUTES), ['attachment' => $attachment->id], absolute: false);
    }

    /** Judged by the content: a page or script renamed to .jpg is refused. */
    private function type(string $path): string
    {
        $size = is_file($path) ? (int) filesize($path) : 0;
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw new InvalidReceiptFile;
        }
        $mime = (string) new finfo(FILEINFO_MIME_TYPE)->file($path);

        return array_key_exists($mime, self::TYPES) ? $mime : throw new InvalidReceiptFile;
    }

    /**
     * Other transactions in effect that a receipt of this one also proves.
     *
     * @return Collection<int, FinancialTransaction>
     */
    public function alsoOn(FinancialTransaction $tx): Collection
    {
        $files = Attachment::query()->whereIn('id', $tx->receipts()->select('attachment_id'))->select('sha256');

        return FinancialTransaction::query()->whereKeyNot($tx->id)->whereDoesntHave('reversedBy')
            ->whereHas('receipts.attachment', fn ($query) => $query->whereIn('sha256', $files))->orderBy('id')->get();
    }

    /** This file on this transaction already, if it is. Asks when it proves another one. Takes the locks for linking it. */
    private function existing(FinancialTransaction $tx, string $sha256, bool $acceptDuplicate): ?Receipt
    {
        FinanceLocks::in($tx->season_id)->transaction($tx)->take();
        $sameFile = Receipt::query()->with('transaction')->whereHas('attachment', fn ($query) => $query->where('sha256', $sha256))->orderBy('id')->get();
        $existing = $sameFile->firstWhere('transaction_id', $tx->id);
        if ($existing !== null) {
            return $existing;
        }
        $others = $sameFile->reject(fn (Receipt $receipt) => $receipt->transaction->isReversed());
        if ($others->isNotEmpty() && ! $acceptDuplicate) {
            throw new ReceiptAlreadyUsed(array_values($others->map(fn (Receipt $receipt) => $receipt->transaction->reference)->all()));
        }

        return null;
    }

    private function save(ActorContext $actor, string $temporaryPath, string $mime, string $sha256): Attachment
    {
        [$extension, $kind] = self::TYPES[$mime];

        return Attachment::create([
            'disk' => self::DISK,
            'path' => $this->put($temporaryPath, $extension),
            'mime' => $mime,
            'size' => (int) filesize($temporaryPath),
            'sha256' => $sha256,
            'kind' => $kind,
            'uploaded_by_user_id' => $actor->user->id,
        ])->refresh();
    }

    private function put(string $temporaryPath, string $extension): string
    {
        $disk = Storage::disk(self::DISK);
        $path = BusinessDate::today()->format('Y/m').'/'.strtolower((string) Str::ulid()).".{$extension}";
        // Files aren't part of a database transaction: take it away again if this or a surrounding one fails.
        DB::afterRollBack(fn () => $disk->delete($path));

        $stream = fopen($temporaryPath, 'rb') ?: throw new InvalidReceiptFile;
        try {
            $disk->put($path, $stream);
        } finally {
            fclose($stream);
        }

        return $path;
    }

    private function link(ActorContext $actor, FinancialTransaction $tx, Attachment $attachment): Receipt
    {
        $receipt = Receipt::create([
            'transaction_id' => $tx->id,
            'attachment_id' => $attachment->id,
            'linked_by_user_id' => $actor->user->id,
        ]);
        $this->audit->record($actor, 'receipt.attached', 'financial_transaction', $tx->id, after: ['receipt_id' => $receipt->id, 'attachment_id' => $attachment->id]);

        return $receipt->refresh();
    }
}
