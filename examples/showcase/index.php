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
$probeLoader = require __DIR__.'/vendor/autoload.php';
if ($probeTraced) pam_native_trace_end();
// #702 probe: one PamNative.start.classLoad section per outermost autoload
// (a parent loaded while its child declares is inside the child's section).
if (function_exists($probeBegin = 'pam_native_trace_begin')) {
    $probeLoader->unregister();
    $probeDepth = 0;
    spl_autoload_register(static function (string $class) use ($probeLoader, $probeBegin, &$probeDepth): void {
        $traced = $probeDepth === 0 && $probeBegin('PamNative.start.classLoad');
        $probeDepth++;
        try {
            $probeLoader->loadClass($class);
        } finally {
            $probeDepth--;
            if ($traced) pam_native_trace_end();
        }
    }, true, true);
}
$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.entryBootstrap');
$probeOuter = $probeTraced;
$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.bootViews');

App::views(
    __DIR__.'/resources/native',
    __DIR__.'/.pam-native/views',
);
if ($probeTraced) pam_native_trace_end();
$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.bootComponents');
App::components(
    __DIR__.'/resources/components',
    __DIR__.'/.pam-native/components',
);
if ($probeTraced) pam_native_trace_end();
$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.bootTheme');
App::theme(\Pam\Native\Theme::pamLab());
if ($probeTraced) pam_native_trace_end();
$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.bootScreens');
$showcase = new Showcase();
$template = new TemplateShowcase();
$gallery = new Gallery();
$commerce = new CommerceDemo();
$finance = new FinanceDemo();
$chat = new ChatDemo();
$field = new FieldDemo();
if ($probeTraced) pam_native_trace_end();
$probeTraced = function_exists($probeBegin = 'pam_native_trace_begin') && $probeBegin('PamNative.start.bootRoutes');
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

if ($probeTraced) pam_native_trace_end();
App::onBack(static function () use ($navigator): void {
    $navigator->pop();
});
if ($probeOuter) pam_native_trace_end();
App::run($navigator);
