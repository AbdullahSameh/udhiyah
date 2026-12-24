<?php

declare(strict_types=1);

use App\Domain\Shared\HasReference;
use Illuminate\Database\Eloquent\Model;

final class ReferencedUser extends Model
{
    use HasReference;

    protected $table = 'users';

    protected static function referencePrefix(): string
    {
        return 'USR';
    }
}

it('computes the reference from the id (A-9)', function (int $id, string $reference) {
    expect((new ReferencedUser)->forceFill(['id' => $id])->reference)->toBe($reference);
})->with([[7, 'USR-0007'], [12345, 'USR-12345']]);

it('finds a record by its reference as people type it', function () {
    $id = user()->id;
    $padded = sprintf('%04d', $id);

    foreach (["USR-{$padded}", "usr-{$id}", " Usr {$id} ", 'USR-'.strtr((string) $id, array_combine(range(0, 9), mb_str_split('٠١٢٣٤٥٦٧٨٩')))] as $typed) {
        expect(ReferencedUser::findByReference($typed)?->getKey())->toBe($id);
    }
});

it('finds nothing for another prefix, a bare number or an unknown id', function () {
    $id = user()->id;

    foreach (["RES-{$id}", (string) $id, 'USR-', '', 'USR-0', 'USR-'.($id + 1), 'USR-'.str_repeat('9', 30)] as $typed) {
        expect(ReferencedUser::findByReference($typed))->toBeNull();
    }
});
