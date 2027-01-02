<?php

declare(strict_types=1);

use Pam\Native\Composables\Sources;
use Pam\Native\EventKind;
use Pam\Native\I18n\I18n;
use Pam\Native\Internal\DependencyTracker;
use Pam\Native\Internal\Runtime;
use Pam\Native\Internal\Wire;

use function Pam\Native\Testing\environment;

$assert = require __DIR__.'/arch_v2_bootstrap.php';
require_once __DIR__.'/../src/Testing/functions.php';

// Without I18n::use(), the active locale is the device language resolved
// against the registered catalogs (pt-BR → pt → the source locale).
$catalogs = static function (): void {
    I18n::reset();
    I18n::catalog('en', ['common' => ['hello' => 'Hello {name}']]);
    I18n::catalog('pt', ['common' => ['hello' => 'Olá {name}']]);
};
$bootMetrics = getenv('PAM_BOOT_METRICS');
putenv('PAM_BOOT_METRICS');

Sources::reset();
$catalogs();
$assert(I18n::locale() === 'en' && I18n::deviceLocaleTag() === null, 'Before the host reports a language, the source locale is active.');
environment(locale: 'pt-BR');
$assert(
    I18n::locale() === 'pt' && I18n::t('common.hello', ['name' => 'Ana']) === 'Olá Ana' && I18n::deviceLocaleTag() === 'pt-BR',
    'The device language applies without I18n::use(): '.I18n::locale(),
);
$assert(I18n::preferredLocale() === null, 'Following the device is not an override.');

environment(locale: 'de-DE');
$assert(I18n::locale() === 'en' && I18n::t('common.hello', ['name' => 'Ana']) === 'Hello Ana', 'A device language without a catalog falls back to the source locale.');

// A catalog registered after the report is found (the resolved locale is not kept stale).
I18n::catalog('de', ['common' => ['hello' => 'Hallo {name}']]);
$assert(I18n::locale() === 'de' && I18n::t('common.hello', ['name' => 'Ana']) === 'Hallo Ana', 'A catalog registered later resolves the device language.');

// The app's override wins; null follows the device again.
environment(locale: 'pt-BR');
I18n::use('en');
$assert(I18n::locale() === 'en' && I18n::t('common.hello', ['name' => 'Ana']) === 'Hello Ana', 'I18n::use() overrides the device language.');
environment(locale: 'de-DE');
$assert(I18n::locale() === 'en', 'A device change does not replace an override.');
I18n::use(null);
$assert(I18n::locale() === 'de', 'I18n::use(null) follows the device again.');

// Android reports the language with its window metrics: a change in place
// (without a restart) re-renders, so copy written with t() follows it.
$dimensions = static function (string $locale): void {
    Runtime::dispatchEvent(0, EventKind::Dimensions->value, Wire::map([
        'width' => 390.0, 'height' => 844.0, 'density' => 3.0, 'appearance' => 1, 'locale' => $locale,
    ]));
};
environment(locale: 'pt-BR');
$dimensions('pt-BR');
$epoch = DependencyTracker::epoch();
$dimensions('pt-BR');
$assert(DependencyTracker::epoch() === $epoch, 'The same language in the window metrics renders nothing again.');
$dimensions('de-AT');
$assert(I18n::locale() === 'de' && DependencyTracker::epoch() > $epoch, 'Another system language in the window metrics switches the copy and re-renders.');
$epoch = DependencyTracker::epoch();
$dimensions('de-CH');
$assert(I18n::locale() === 'de' && DependencyTracker::epoch() === $epoch, 'A tag that resolves to the same catalog renders nothing again.');
I18n::use('pt');
$epoch = DependencyTracker::epoch();
$dimensions('en-GB');
$assert(I18n::locale() === 'pt' && DependencyTracker::epoch() === $epoch, 'With an override, a device change renders nothing again.');
I18n::use(null);
$assert(I18n::locale() === 'en', 'Without the override, the last reported device language applies.');

// The first frame: the host exports the language in PAM_BOOT_METRICS before PHP starts.
Sources::reset();
$catalogs();
putenv('PAM_BOOT_METRICS='.json_encode(['width' => 390, 'height' => 844, 'locale' => 'pt-BR']));
$assert(I18n::locale() === 'pt' && I18n::deviceLocaleTag() === 'pt-BR', 'The boot metrics give the first frame the device language.');
environment(locale: 'en-US');
$assert(I18n::locale() === 'en', 'A later report replaces the boot language.');
Sources::reset();
$assert(I18n::locale() === 'pt', 'After a reset the boot language applies again, until the host reports.');
foreach (['{', json_encode(['locale' => 42]), json_encode(['locale' => '  ']), json_encode(['locale' => str_repeat('a', 65)])] as $bad) {
    putenv('PAM_BOOT_METRICS='.$bad);
    I18n::forgetDevice();
    $assert(I18n::locale() === 'en' && I18n::deviceLocaleTag() === null, 'Unusable boot metrics leave the source locale: '.$bad);
}

$bootMetrics === false ? putenv('PAM_BOOT_METRICS') : putenv('PAM_BOOT_METRICS='.$bootMetrics);
Sources::reset();
I18n::reset();
