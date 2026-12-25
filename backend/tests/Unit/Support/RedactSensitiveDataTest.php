<?php

declare(strict_types=1);

use App\Support\Logging\RedactSensitiveData;
use Illuminate\Database\Eloquent\Model;
use Monolog\Level;
use Monolog\LogRecord;

$record = fn (string $msg, array $ctx = []) => new LogRecord(new DateTimeImmutable, 'test', Level::Info, $msg, $ctx);
it('masks long digit runs in message and context', function () use ($record) {
    $out = (new RedactSensitiveData)($record('paid from 01112345678 and +20 101 234 5678', ['phone' => '٠١١١٢٣٤٥٦٧٨', 'amount' => '5000']));
    expect($out->message)->toBe('paid from [number…678] and [number…678]')
        ->and($out->context['phone'])->toBe('[number…678]')->and($out->context['amount'])->toBe('5000');
});
it('redacts secret-looking keys recursively', function () use ($record) {
    $out = (new RedactSensitiveData)($record('x', ['api_key' => 'sk-1', 'nested' => ['Authorization' => 'Bearer z'], 'note' => 'ok']));
    expect($out->context)->toBe(['api_key' => '[redacted]', 'nested' => ['Authorization' => '[redacted]'], 'note' => 'ok']);
});

it('masks long numbers stored as integers', function () use ($record) {
    $out = (new RedactSensitiveData)($record('x', ['chat_id' => 201112345678, 'piasters' => 2250000]));
    expect($out->context)->toBe(['chat_id' => '[number…678]', 'piasters' => 2250000]);
});
it('masks numbers inside exceptions, their traces and causes', function () use ($record) {
    $e = new RuntimeException('saving 01112345678 failed', previous: new LogicException('duplicate +201098765432'));
    $text = (new RedactSensitiveData)($record('x', ['exception' => $e]))->context['exception'];
    expect($text)->toContain('RuntimeException', 'LogicException', '[number…678]', '[number…432]')->not->toContain('01112345678', '1098765432');
});
it('still masks text that is not valid UTF-8', function () use ($record) {
    expect((new RedactSensitiveData)($record("\xFF 01112345678"))->message)->toContain('[number…678]')->not->toContain('0111234');
});
it('masks phones however they are written', function (string $phone) use ($record) {
    $out = (new RedactSensitiveData)($record("call {$phone} now"))->message;
    expect($out)->toBe('call [number…678] now');
})->with(['(011) 1234 5678', '011/1234/5678', '011  1234  5678', "011\u{200E}1234\u{200F}5678", '+2 (011) 1234-5678']);
it('keeps dates and times readable', function () use ($record) {
    $out = (new RedactSensitiveData)($record('at 2026-12-24 18:32:05 for 01112345678, due 2026-12-24 01112345678'))->message;
    expect($out)->toBe('at 2026-12-24 18:32:05 for [number…678], due 2026-12-24 [number…678]');
});
it('masks data inside objects', function () use ($record) {
    $model = (new class extends Model {})->forceFill(['phone' => '+201112345678', 'city' => 'Giza']);
    $out = json_encode((new RedactSensitiveData)($record('x', ['a' => $model, 'b' => collect([$model]), 'c' => (object) ['token' => 'abc'], 'd' => str('01112345678')]))->context);
    expect($out)->toContain('Giza')->not->toContain('1112345')->not->toContain('abc');
});
it('leaves dates and enums in the context alone', function () use ($record) {
    $context = ['at' => new DateTimeImmutable('2026-12-24'), 'level' => Level::Info];
    expect((new RedactSensitiveData)($record('x', $context))->context)->toBe($context);
});
it('redacts secrets inside text', function (string $text, string $secret) use ($record) {
    expect((new RedactSensitiveData)($record($text))->message)->toContain('[redacted]')->not->toContain($secret);
})->with([
    // Built here, so that secret scanners don't take it for a real bot token.
    ['GET https://api.telegram.org/bot123456789:'.str_repeat('x', 35).'/getMe', 'xxxx'],
    ['Authorization: Bearer eyJhbGciOi.abc', 'eyJhbGciOi'],
    ['login?password=hunter22&x=1', 'hunter22'],
    ['{"api_key":"sk-abcdef"}', 'sk-abcdef'],
]);
it('keeps token counts', function () use ($record) {
    $context = ['input_tokens' => 1200, 'output_tokens' => 80];
    expect((new RedactSensitiveData)($record('x', $context))->context)->toBe($context)
        ->and((new RedactSensitiveData)($record('x', ['tokens' => ['abc']]))->context)->toBe(['tokens' => '[redacted]']);
});
