<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Intake;

use App\Domain\Customers\CustomerService;
use App\Domain\Finance\PaymentMethod;
use App\Support\ArabicText;
use App\Support\Digits;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\Phone\PhoneNormalizer;
use App\Support\ShareFraction;

/** Reads a message with fixed rules (P-10). What it isn't sure about it leaves out, and the bot asks. */
final class MessageReader
{
    /** All words are written as ArabicText::normalizeForComparison() returns them. */
    private const array PAID = ['دفع', 'يدفع', 'دفعه', 'حول', 'سدد', 'قسط', 'عربون', 'مقدم', 'دفعلي', 'دفعلنا', 'دفعولي', 'سددلي', 'سددلنا', 'حوللي', 'حوللنا', 'استلمت', 'استلمنا', 'استلام', 'قبضت', 'قبضنا', 'paid', 'sent', 'transferred', 'payment', 'received'];

    /** Money came in, but only when a sum is mentioned: people also receive news and take medicine. */
    private const array RECEIVED = ['اخدت', 'اخذت', 'خدت', 'اخدنا', 'خدنا', 'وصلني', 'وصلنا', 'وصلي', 'سلمني', 'سلمنا', 'بعتلي', 'بعتلنا', 'باعتلي', 'جابلي', 'جابلنا', 'اداني', 'ادانا', 'ادالي', 'got', 'gave'];

    /** With a share they mean a booking. */
    private const array WANTS = ['عايز', 'عايزه', 'عاوز', 'عاوزه', 'هياخد', 'هتاخد', 'هاخد', 'ياخد', 'wants', 'takes'];

    private const array BOOKED = ['حجز', 'احجز', 'يحجز', 'محجوز', 'محجوزه', 'محجوزلي', 'محجوزله', 'محجوزلها', 'حجزت', 'حجزنا', 'حاجز', 'حاجزه', 'حجزلي', 'حجزله', 'احجزلي', 'احجزلنا', 'احجزله', 'احجزلها', 'هيحجز', 'هتحجز', 'تحجز', 'نحجز', 'booked', 'reserved', 'reservation', 'booking'];

    private const array UNCLEAR = ['مزرعه', 'مزارع', 'استرداد', 'رجع', 'رجعت', 'رجوع', 'مرتجع', 'رد', 'رديت', 'دفعت', 'حولت', 'ذبح', 'جزار', 'مصروف', 'مصاريف', 'farm', 'refund', 'butcher', 'expense'];

    /** "She paid" and "I paid" are written the same. */
    private const array SHE_OR_I_PAID = ['دفعت', 'حولت'];

    /** Before the name of a woman; most other names of women end in ة. */
    private const array HER_TITLES = ['الحاجه', 'حاجه', 'مدام', 'ام'];

    private const array SHARES = ['نصف' => 2, 'نص' => 2, 'ثلث' => 3, 'تلت' => 3, 'ربع' => 4, 'خمس' => 5, 'سدس' => 6, 'سبع' => 7, 'half' => 2, 'quarter' => 4];

    private const array PLURAL_SHARES = ['انصاف' => 2, 'اثلاث' => 3, 'ارباع' => 4, 'اخماس' => 5, 'اسداس' => 6, 'اسباع' => 7, 'quarters' => 4];

    /** After a share they say that it is one of a cow. */
    private const array COWS = ['بقره', 'عجل', 'حصه', 'اضحيه', 'cow', 'share'];

    private const array MILLION = ['مليون', 'ملايين', 'million'];

    /** Known words that are also names, or part of them, when nothing stands between. */
    private const array NAMES = ['ورد'];

    private const array SURNAMES = ['الجزار'];

    private const array THOUSAND = ['الف', 'الاف', 'تلاف', 'thousand'];

    /** A number before one of these is no amount of money. */
    private const array NOT_MONEY = ['مليون', 'ملايين', 'كيلو', 'كجم', 'كيلوجرام', 'ك', 'kg', 'k', 'm', 'million', 'بقره', 'بقرات', 'عجل', 'عجول', 'حصه', 'حصص', 'cow', 'cows', 'share', 'shares'];

    /** A number after one of these, or a share before one, is a time or a weight. */
    private const array TIME = ['ساعه', 'سنه', 'شهر', 'دقيقه', 'hour', 'year'];

    private const array CURRENCY = ['جنيه', 'جنيها', 'ج', 'ج.م', 'جم', 'egp', 'le', 'pounds'];

    private const array NUMBERS = ['واحد', 'اثنين', 'اتنين', 'ثلاثه', 'تلاته', 'ثلاث', 'تلات', 'اربعه', 'اربع', 'خمسه', 'سته', 'ست', 'سبعه', 'ثمانيه', 'تمانيه', 'ثمان', 'تمن', 'تسعه', 'تسع',
        'عشره', 'عشر', 'عشرين', 'ثلاثين', 'تلاتين', 'اربعين', 'خمسين', 'ستين', 'سبعين', 'ثمانين', 'تمانين', 'تسعين', 'مائه', 'مئه', 'ميه', 'ميت', 'ميتين', 'مائتين', 'الفين'];

    private const array OTHER = ['و', 'من', 'في', 'على', 'عن', 'مع', 'يوم', 'اليوم', 'امس', 'امبارح', 'النهارده', 'مبلغ', 'رقم', 'رقمه', 'وزن', 'موبايل', 'تليفون', 'تلفون', 'هاتف', 'عميل', 'العميل', 'زبون', 'باقي', 'كامل', 'كامله', 'تم', 'وصل', 'وصلت', 'بعت', 'سلم', 'سلمت', 'سلملي', 'استلم',
        'for', 'from', 'by', 'and', 'via', 'a', 'the', 'of', 'in', 'number', 'phone', 'mobile', 'customer'];

    private const array METHODS = [
        '/\b(?:و|ب|بال)?(?:فودافون(?: كاش)?|vodafone(?: cash)?)\b/u' => PaymentMethod::VodafoneCash,
        '/\b(?:و|ب|بال)?(?:انستا ?باي|انستا|insta ?pay|insta)\b/u' => PaymentMethod::InstaPay,
        '/\b(?:و|ب|بال)?(?:تحويل بنكي|bank transfer)\b/u' => PaymentMethod::BankTransfer,
        '/\b(?:و|ب|بال)?(?:محفظه|wallet)\b/u' => PaymentMethod::OtherWallet,
        '/\b(?:و|ب|بال)?(?:كاش|نقدي|نقدا|cash)\b/u' => PaymentMethod::Cash,
    ];

    public function read(string $text): MessageFacts
    {
        $rest = ' '.preg_replace('/[\s\p{Z}]+/u', ' ', Digits::fromInput($text)).' ';
        $phones = PhoneNormalizer::candidatesFromText($text);
        foreach ($phones as $phone) {
            $rest = self::without($rest, $phone);
        }
        // Too many digits for an amount, and no phone either.
        $rest = (string) preg_replace_callback('/\+?\d(?:[ \-]?\d)*+/', fn (array $m) => strlen((string) preg_replace('/\D/', '', $m[0])) >= 10 ? ' # ' : $m[0], $rest);

        // "50 000" is one number.
        $rest = (string) preg_replace_callback('/(?<![\d.,])\d{1,3}(?: 000)+(?!\d|[.,]\d)/', fn (array $m) => str_replace(' ', '', $m[0]), $rest);

        $shares = [];
        $rest = (string) preg_replace_callback('/\d{1,4}(?: ?\/ ?\d{1,4})+/', function (array $m) use (&$shares): string {
            $shares[] = self::share($m[0]);

            return ' # ';
        }, $rest);

        $method = $this->method($rest);
        $rest = (string) preg_replace('/(\d)(?=(?:ألف|الف|آلاف|الاف|تلاف|جنيه|ج)(?:\s|\p{P}))/u', '$1 ', $rest);
        $words = array_values(array_filter(array_map(fn (string $word) => (string) preg_replace('/^[\p{P}\p{S}]+(?<!#)|[\p{P}\p{S}]+(?<!#)$/u', '', $word), explode(' ', $rest)), fn (string $word) => $word !== ''));
        $plain = array_map(self::known(...), $words);
        // A date is no share and doesn't stand in the way of one; a share that isn't clear does.
        [$inWords, $used, $isMoney] = $this->shareWords($words, $plain);
        $shares = [...array_values(array_filter($shares)), ...$inWords];

        $amounts = $isMoney ? [] : $this->amounts($plain, $used);
        $name = $this->name($words, $plain);
        $hasSum = $isMoney || $phones !== [] || array_any($amounts, fn (Money $m) => $m->piasters >= MessageFacts::LEAST_IN_GROUP);
        $isPaidByHer = $phones !== [] && self::isPaidByHer($words, $plain);
        // "أحمد ربع" and nothing else.
        $isNameAndShare = $name !== null && count($words) === count(explode(' ', $name)) + 1;

        return new MessageFacts(
            $phones,
            $amounts,
            count($shares) === 1 ? $shares[0] : null,
            $method,
            $name,
            $isPaidByHer || array_intersect($plain, self::PAID) !== [] || ($hasSum && array_intersect($plain, self::RECEIVED) !== []),
            array_intersect($plain, self::BOOKED) !== [],
            ! $isPaidByHer && array_intersect($plain, self::UNCLEAR) !== [],
            preg_match('/[?؟]/u', $text) === 1,
            $isNameAndShare || array_intersect($plain, [...self::COWS, ...self::WANTS]) !== [],
            $isMoney || $this->hasUnreadAmount($plain, $used),
            array_any($plain, fn (string $word) => preg_match('/^0\d{3,}$/D', $word) === 1),
        );
    }

    /** The amount, when the text says nothing else. */
    public function onlyAmount(string $text): ?Money
    {
        $facts = $this->read($text);

        return count($facts->amounts) === 1 && $facts->phones === [] && $facts->name === null && $facts->share === null ? $facts->amounts[0] : null;
    }

    /** Not even another word that means nothing here: "5000", "5 آلاف", "٥٠٠٠ جنيه". */
    public function isOnlyAmount(string $text): bool
    {
        return preg_match('/^[\d.,\s]+(?:ألف|الف|آلاف|الاف|تلاف|thousand)?\s*(?:جنيه|جنيها|ج|ج\.م|جم|egp|le|pounds)?\.?$/iuD', Digits::fromInput($text)) === 1
            && $this->onlyAmount($text) !== null;
    }

    /** Whether a reply to something saved says that it is wrong: a word for it, or another amount. */
    public function saysWrong(string $text): bool
    {
        $words = preg_split('/[\s\p{P}]+/u', ArabicText::normalizeForComparison($text)) ?: [];

        return $this->isOnlyAmount($text) || array_intersect($words, ['غلط', 'الغلط', 'غلطه', 'غلطان', 'خطا', 'الخطا', 'صحح', 'صححها', 'تصحيح', 'عدل', 'عدلها', 'تعديل', 'الصح', 'wrong', 'mistake', 'correct']) !== [];
    }

    /** "450 كيلو" is a weight of 450. */
    public static function withoutKg(string $text): string
    {
        return (string) preg_replace('/\s*(?:كيلو\s?جرام|كيلو|كجم|kg)\s*$/iu', '', $text);
    }

    private static function without(string $text, string $phone): string
    {
        $at = strpos($text, $phone);

        return $at === false ? $text : substr_replace($text, ' # ', $at, strlen($phone));
    }

    private static function share(string $text): ?ShareFraction
    {
        try {
            return ShareFraction::parse($text);
        } catch (InvalidValue) {
            return null; // a date
        }
    }

    /** The word without "و" or a preposition in front, when that makes it a word we know: "ودفع", "للجزار". */
    private static function known(string $word): string
    {
        $word = ArabicText::normalizeForComparison($word);
        if (in_array($word, self::NAMES, true)) {
            return $word;
        }
        $all = self::vocabulary();
        foreach (['', 'و', 'ال', 'وال', 'لل', 'ل', 'ول', 'ب', 'بال'] as $prefix) {
            $rest = $prefix !== '' && str_starts_with($word, $prefix) ? substr($word, strlen($prefix)) : $word;
            // One letter that is left over means nothing: "وج" is no currency.
            if ((in_array($rest, $all, true) || self::isNumberWord($rest)) && ($rest === $word || mb_strlen($rest) > 1)) {
                return $rest;
            }
        }

        return preg_match('/^و\d/u', $word) === 1 ? mb_substr($word, 1) : $word;
    }

    /** @return list<string> every word that means something here, and so is no name */
    private static function vocabulary(): array
    {
        return [...self::PAID, ...self::RECEIVED, ...self::BOOKED, ...self::WANTS, ...self::UNCLEAR, ...array_keys(self::SHARES), ...array_keys(self::PLURAL_SHARES), ...self::THOUSAND,
            ...self::NOT_MONEY, ...self::TIME, ...self::CURRENCY, ...self::NUMBERS, ...self::OTHER];
    }

    private function method(string &$text): ?PaymentMethod
    {
        $plain = ArabicText::normalizeForComparison($text);
        $found = [];
        foreach (self::METHODS as $pattern => $method) {
            if (preg_match($pattern, $plain) === 1) {
                $found[] = $method;
                $plain = (string) preg_replace($pattern, '#', $plain);
            }
        }
        $words = explode(' ', trim($text));
        $text = ' '.implode(' ', array_filter($words, fn (string $word) => ! $this->isMethodWord($word))).' ';

        return count($found) === 1 ? $found[0] : null;
    }

    private function isMethodWord(string $word): bool
    {
        $word = mb_trim(ArabicText::normalizeForComparison($word), '.,،'); // trim() would cut letters in two

        return in_array(preg_replace('/^(?:و|ب|بال)(?=.{3})/u', '', $word), ['فودافون', 'كاش', 'انستا', 'انستاباي', 'باي', 'تحويل', 'بنكي', 'محفظه', 'نقدي', 'نقدا', 'vodafone', 'cash', 'instapay', 'insta', 'pay', 'wallet', 'bank', 'transfer'], true)
            || in_array($word, ['باي', 'بنكي'], true);
    }

    /**
     * A number before the word multiplies it: "2 سبع" is 2/7.
     *
     * @param  list<string>  $words  as they were written
     * @param  list<string>  $plain
     * @return array{list<ShareFraction|null>, list<int>, bool} the shares (null: one that isn't clear), which words were their numbers, and whether an amount may be meant
     */
    private function shareWords(array $words, array $plain): array
    {
        [$shares, $used, $isMoney] = [[], [], false];
        foreach ($plain as $i => $word) {
            $denominator = self::SHARES[$word] ?? self::PLURAL_SHARES[$word] ?? null;
            $before = $plain[$i - 1] ?? '';
            // "خمس آلاف" is a number of pounds.
            if ($denominator === null || in_array($plain[$i + 1] ?? '', [...self::THOUSAND, ...self::TIME, 'كيلو', 'kg'], true)) {
                continue;
            }
            $isJoined = str_starts_with(ArabicText::normalizeForComparison($words[$i]), 'و');
            $isOfCow = in_array($plain[$i + 1] ?? '', self::COWS, true);
            if (preg_match('/^\d{1,2}$/D', $before) === 1 && ! $isJoined) {
                $used[] = $i - 1;
                $shares[] = self::share("{$before}/{$denominator}");
            } elseif (! $isOfCow && (preg_match('/^\d/', $before) === 1 || in_array($before, [...self::THOUSAND, ...self::CURRENCY], true))) {
                [$shares[], $isMoney] = [null, true]; // "5 آلاف ونص"
            } else {
                $shares[] = isset(self::PLURAL_SHARES[$word]) || self::isNumberWord($before) ? null : ShareFraction::of(1, $denominator);
            }
        }

        return [$shares, $used, $isMoney];
    }

    /**
     * None at all when a number is only partly understood: a part of an amount is worse than a question.
     *
     * @param  list<string>  $words
     * @param  list<int>  $used  numbers that belong to a share
     * @return list<Money>
     */
    private function amounts(array $words, array $used): array
    {
        $amounts = [];
        foreach ($words as $i => $word) {
            $next = $words[$i + 1] ?? '';
            $before = $words[$i - 1] ?? '';
            if (self::isNumberWord($word) || in_array($word, self::MILLION, true) || (in_array($word, self::THOUSAND, true) && preg_match('/^\d/', $before) !== 1)) {
                return [];
            }
            if (preg_match('/^\d/', $word) !== 1 || in_array($i, $used, true) || in_array($next, self::NOT_MONEY, true) || in_array($before, self::TIME, true)) {
                continue;
            }
            // "5 500": one amount or two?
            if (preg_match('/^\d{3}$/D', $word) === 1 && preg_match('/^\d{1,3}$/D', $before) === 1) {
                return [];
            }
            // A short phone number.
            if (preg_match('/^0\d/', $word) === 1) {
                return [];
            }
            try {
                $amount = Money::parsePositive($word);
                $amounts[] = in_array($next, self::THOUSAND, true) ? Money::fromPiasters($amount->piasters * 1000) : $amount;
            } catch (InvalidValue) {
                if (preg_match('/^[\d.,]+$/D', $word) === 1) {
                    return [];
                }
            }
        }

        return $amounts;
    }

    /**
     * True when an amount was left out because it was only partly understood.
     *
     * @param  list<string>  $words
     * @param  list<int>  $used
     */
    private function hasUnreadAmount(array $words, array $used): bool
    {
        $isRead = $this->amounts($words, $used) !== [];
        foreach ($words as $i => $word) {
            $next = $words[$i + 1] ?? '';
            if (in_array($next, [...self::THOUSAND, ...self::MILLION, ...self::CURRENCY], true)
                && (self::isNumberWord($word) || in_array($word, [...self::THOUSAND, ...self::MILLION], true) || isset(self::SHARES[$word]))) {
                return true; // "خمسة آلاف", "ألف جنيه"
            }
            // "5 500": one amount or two?
            if (! $isRead && preg_match('/^(?!0\d)[\d.,]+$/D', $word) === 1 && ! in_array($i, $used, true) && ! in_array($next, self::NOT_MONEY, true)
                && ! in_array($words[$i - 1] ?? '', self::TIME, true)) {
                return true;
            }
        }

        return false;
    }

    private static function isNumberWord(string $word): bool
    {
        return in_array($word, self::NUMBERS, true) || preg_match('/^(?:تلت|تلات|ثلاث|ربع|اربع|خمس|ست|سبع|تمن|ثمان|تسع)(?:ميه|مائه|مئه|مايه|ميت)$/u', $word) === 1;
    }

    /**
     * "الحاجة عزة 01012345678 دفعت 5000": a woman comes first, and nobody is mentioned after the verb who may have got the money.
     *
     * @param  list<string>  $words
     * @param  list<string>  $plain
     */
    private static function isPaidByHer(array $words, array $plain): bool
    {
        $verbs = array_keys(array_intersect($plain, self::UNCLEAR));
        if (count($verbs) !== 1 || ! in_array($plain[$verbs[0]], self::SHE_OR_I_PAID, true)) {
            return false;
        }
        $first = array_find_key($words, fn (string $word) => $word !== '#');
        $isHer = $first < $verbs[0] && (in_array($plain[$first], self::HER_TITLES, true) || (str_ends_with($words[$first], 'ة') && ! in_array($plain[$first], self::vocabulary(), true)));

        return $isHer && array_all(array_slice($plain, $verbs[0] + 1, null, true), fn (string $word, int $i) => ! str_starts_with($words[$i], 'ل')
            && (preg_match('/^[#\d]/', $word) === 1 || in_array($word, self::vocabulary(), true)));
    }

    /**
     * The first words nobody knows, as they were written.
     *
     * @param  list<string>  $words
     * @param  list<string>  $plain
     */
    private function name(array $words, array $plain): ?string
    {
        $known = self::vocabulary();
        $name = [];
        foreach ($words as $i => $word) {
            if (preg_match('/^[\p{L}\p{M}\'\-.]+$/u', $word) === 1 && ((! in_array($plain[$i], $known, true) && ! self::isNumberWord($plain[$i])) || ($name !== [] && in_array(ArabicText::normalizeForComparison($word), self::SURNAMES, true)))) {
                // "حجز لأحمد". Only before an alef with a hamza: ليلى and لؤي are names.
                $name[] = $name === [] ? (string) preg_replace('/^ل(?=[أإ])/u', '', $word) : $word;
            } elseif ($name !== []) {
                break;
            }
        }
        $name = implode(' ', $name);

        return mb_strlen($name) > 1 && mb_strlen($name) <= CustomerService::MAX_NAME ? $name : null;
    }
}
