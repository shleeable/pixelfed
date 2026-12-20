<?php

use App\Util\Localization\Localization;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('knows which locales are written right to left', function (string $locale, string $dir) {
    expect(Localization::direction($locale))->toBe($dir);
})->with([
    ['ar-SA', 'rtl'],
    ['he-IL', 'rtl'],
    ['fa-IR', 'rtl'],
    ['ps-AF', 'rtl'],
    ['ckb-IR', 'rtl'],
    ['ug-CN', 'rtl'],
    ['syc-SY', 'rtl'],
    ['ur', 'rtl'],
    ['en-US', 'ltr'],
    ['de-DE', 'ltr'],
    ['ku-TR', 'ltr'],
    ['sr-Cyrl', 'ltr'],
    ['zh-TW', 'ltr'],
    ['en-x-pirate', 'ltr'],
    ['AR_sa', 'rtl'],
    ['', 'ltr'],
]);

it('lets an explicit script decide the direction', function () {
    expect(Localization::direction('ku-Arab'))->toBe('rtl')
        ->and(Localization::direction('ug-Latn'))->toBe('ltr')
        ->and(Localization::direction('az-Arab-IR'))->toBe('rtl');
});

it('covers every right to left locale we ship', function () {
    $rtl = array_values(array_filter(
        Localization::languages(),
        fn ($code) => Localization::direction($code) === 'rtl'
    ));

    sort($rtl);

    expect($rtl)->toBe(['ar-SA', 'ckb-IR', 'fa-IR', 'he-IL', 'ps-AF', 'syc-SY', 'ug-CN']);
});

it('sets dir on the html element', function (string $path, string $locale, string $dir) {
    config(['pixelfed.open_registration' => true]);

    $this->withSession(['locale' => $locale])
        ->get($path)
        ->assertSee('<html lang="'.$locale.'" dir="'.$dir.'"', false);
})->with([
    'web app, rtl' => ['/', 'ar-SA', 'rtl'],
    'web app, ltr' => ['/', 'en-US', 'ltr'],
    'auth pages, rtl' => ['/login', 'he-IL', 'rtl'],
    'auth pages, ltr' => ['/login', 'de-DE', 'ltr'],
    'docs pages, rtl' => ['/site/language', 'fa-IR', 'rtl'],
    'error pages, rtl' => ['/this-page-does-not-exist-'.uniqid(), 'ar-SA', 'rtl'],
]);
