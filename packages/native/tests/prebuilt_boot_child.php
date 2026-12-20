<?php

declare(strict_types=1);

// Child of prebuilt_components.php: boots one bundle's components the way
// App::components() does on a device and reports, as JSON, whether the
// compiler was loaded. Needs its own process: the parent already loaded it.
$assert = require __DIR__.'/arch_v2_bootstrap.php';

[, $sourcePath, $cachePath] = $argv;
\Pam\Native\App::components($sourcePath, $cachePath);
$afterBoot = class_exists(\Pam\Native\Internal\PamPhpCompiler::class, false);
$tag = \Pam\Native\TemplateRegistry::isCompiledComponent('Badge');
// First use of the component: its class file is written from the pack.
$element = \Pam\Native\App::make('Pam\\Native\\Tests\\Prebuilt\\Badge', ['label' => 'Ok'])->toElement();

echo json_encode([
    'compilerAfterBoot' => $afterBoot,
    'compilerAfterRender' => class_exists(\Pam\Native\Internal\PamPhpCompiler::class, false),
    'tag' => $tag,
    'classes' => $element->domClasses(),
    'cache' => glob($cachePath.'/*') ?: [],
], JSON_THROW_ON_ERROR), "\n";
