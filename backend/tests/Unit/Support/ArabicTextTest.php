<?php

declare(strict_types=1);

use App\Support\ArabicText;

it('treats spelling variants as equal', fn (string $a, string $b) => expect(ArabicText::normalizeForComparison($a))->toBe(ArabicText::normalizeForComparison($b)))
    ->with([['أحمد  محمد', 'احمد محمد'], ['مُحَمَّد', 'محمد'], ['فاطمة', 'فاطمه'], ['مصطفى', 'مصطفي'], ['إيمان', 'ايمان'], ['محـمد', 'محمد']]);
it('keeps different names different', fn () => expect(ArabicText::normalizeForComparison('أحمد محمد'))->not->toBe(ArabicText::normalizeForComparison('أحمد محمود')));
it('ignores letter case and invisible marks', fn () => expect(ArabicText::normalizeForComparison(" \u{200F}Ahmed  ALI "))->toBe('ahmed ali'));
