<?php

declare(strict_types=1);

beforeEach(fn () => fakeTelegram());

it('answers two users in two languages from the same worker (AC-55)', function () {
    [$en, $ar] = [linkedUser('en'), linkedUser('ar')];
    currentSeason();
    $before = app()->getLocale();
    says($en, '/menu');
    says($ar, '/menu');
    expect(lastButtons($en))->toContain('New reservation')->and(lastButtons($ar))->toContain('حجز جديد')->and(app()->getLocale())->toBe($before);
});

it('changes the language here and in the panel together', function () {
    $u = linkedUser('ar');
    currentSeason();
    says($u, '/language');
    taps($u, 'English');
    expect($u->fresh()->locale)->toBe('en')->and(lastButtons($u))->toContain('New reservation');
});
