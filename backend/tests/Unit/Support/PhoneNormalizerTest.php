<?php

declare(strict_types=1);

use App\Support\Phone\PhoneNormalizer;

it('normalizes Egyptian mobile formats (spec §4.2 table)', fn (string $in) => expect(PhoneNormalizer::normalize($in)->e164)->toBe('+201112345678'))
    ->with(['01112345678', '+201112345678', '00201112345678', '011 1234 5678', '٠١١١٢٣٤٥٦٧٨', '۰۱۱۱۲۳۴۵۶۷۸', '201112345678',
        '+2 0111 234 5678', "\u{200F}01112345678", "011\u{00A0}1234\u{00A0}5678", '011-1234-5678', '(011) 1234 5678']);
it('accepts the four mobile prefixes', fn (string $in, string $out) => expect(PhoneNormalizer::normalize($in)->e164)->toBe($out))
    ->with([['01012345678', '+201012345678'], ['01212345678', '+201212345678'], ['01512345678', '+201512345678']]);
it('rejects without inventing or dropping digits', function (string $in, string $err) {
    $r = PhoneNormalizer::normalize($in);
    expect($r->isValid())->toBeFalse()->and($r->error)->toBe($err)->and($r->e164)->toBeNull();
})->with([['', 'empty'], ['   ', 'empty'], ['011123456789', 'not_egyptian_mobile'], ['0111234567', 'not_egyptian_mobile'],
    ['+2001112345678', 'not_egyptian_mobile'], ['01312345678', 'not_egyptian_mobile'], ['1112345678', 'not_egyptian_mobile'],
    ['+44 7700 900123', 'not_egyptian_mobile'], ['0111234567x', 'invalid_characters'], ['01112345678+', 'invalid_characters']]);
it('finds phone candidates in free text', function () {
    expect(PhoneNormalizer::candidatesFromText('أحمد محمد 01112345678 حجز ربع عجل ودفع 5,000 جنيه إنستا باي'))->toBe(['01112345678'])
        ->and(PhoneNormalizer::candidatesFromText('رقمين ٠١١١٢٣٤٥٦٧٨ و +20 101 234 5678'))->toBe(['01112345678', '+20 101 234 5678'])
        ->and(PhoneNormalizer::candidatesFromText('حولت 50 ألف لمزرعة الخير'))->toBe([]);
});
it('formats back to local', fn () => expect(PhoneNormalizer::toLocal('+201112345678'))->toBe('01112345678'));
it('accepts pasted dashes and invisible spaces', fn (string $in) => expect(PhoneNormalizer::normalize($in)->e164)->toBe('+201112345678'))
    ->with(["011\u{2011}1234\u{2013}5678", "011\u{202F}1234\u{2009}5678", "\u{202A}+20 111 234 5678\u{202C}"]);
it('keeps a phone apart from an amount next to it', function (string $text, array $found) {
    expect(PhoneNormalizer::candidatesFromText($text))->toBe($found);
})->with([
    ['01112345678 5000', ['01112345678']],
    ['5000 01112345678', ['01112345678']],
    ['01112345678 01012345678', ['01112345678', '01012345678']],
    ["\u{200F}٠١١\u{00A0}١٢٣٤\u{00A0}٥٦٧٨", ['011 1234 5678']],
]);
it('never cuts digits off a number that is wrong', function (string $text, array $found) {
    expect(PhoneNormalizer::candidatesFromText($text))->toBe($found);
})->with([
    ['011123456789', ['011123456789']],
    ['0111 234 5678 9', ['0111 234 5678 9']],
    ['+20 01112345678', ['+20 01112345678']],
    ['1234 5678 9012 3456', []],
]);
