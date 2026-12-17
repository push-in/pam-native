<?php

declare(strict_types=1);

use App\BenchmarkScenarios;
use App\BenchmarkStream;
use App\Showcase;
use App\TemplateShowcase;
use App\Gallery;
use App\CommerceDemo;
use App\FinanceDemo;
use App\ChatDemo;
use App\FieldDemo;
use Pam\Native\App;
use Pam\Native\Navigation\NavigationTransition;
use Pam\Native\Routing\Route;

$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.entryAutoload');
require __DIR__.'/vendor/autoload.php';
if ($probeTraced) pam_native_trace_end();
$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.entryBootstrap');

App::views(
    __DIR__.'/resources/native',
    __DIR__.'/.pam-native/views',
);
// Components live under src/, like an app from `pam init`: the release
// bundle precompiles src/ only, so a launch boots them from the pack.
App::components(__DIR__.'/src', __DIR__.'/.pam-native/components');
App::theme(\Pam\Native\Theme::pamLab());
$showcase = new Showcase();
$template = new TemplateShowcase();
$gallery = new Gallery();
$commerce = new CommerceDemo();
$finance = new FinanceDemo();
$chat = new ChatDemo();
$field = new FieldDemo();
$navigator = Route::stack(
    name: 'showcase',
    initial: 'gallery',
    routes: static function () use ($gallery, $commerce, $finance, $chat, $field, $showcase, $template): void {
        Route::screen('gallery', $gallery);
        Route::screen('commerce', $commerce);
        Route::screen('finance', $finance);
        Route::screen('chat', $chat);
        Route::screen('field', $field);
        // Screens with state are components: a closure route is a factory,
        // called once per route entry, so the element it returns never
        // renders again.
        Route::screen('home', $showcase);
        Route::screen('details', Showcase::details(...));
        Route::screen('stream', BenchmarkStream::class);
        Route::screen('images', BenchmarkScenarios::images(...));
        Route::screen('tags', $template);
    },
    transition: NavigationTransition::PlatformDefault,
    durationMs: 240,
);

App::onBack(static function () use ($navigator): void {
    $navigator->pop();
});
if ($probeTraced) pam_native_trace_end();
App::run($navigator);
