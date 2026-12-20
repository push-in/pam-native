<?php

declare(strict_types=1);

// Child of prebuilt_plugin_components.php: boots a staged bundle's own and
// plugin components the way App::run() does on a device (App::components(),
// then PluginManager::boot()) and reports, as JSON, whether the compiler was
// loaded and what was compiled on the "device".
$assert = require __DIR__.'/arch_v2_bootstrap.php';

[, $root] = $argv;
\Pam\Native\App::components($root.'/src', $root.'/.pam-native/components');
\Pam\Native\Plugin\PluginManager::boot($root);
$afterBoot = class_exists(\Pam\Native\Internal\PamPhpCompiler::class, false);
$element = \Pam\Native\App::make('Acme\\Fields\\PluginField', ['label' => 'Ok'])->toElement();

echo json_encode([
    'compilerAfterBoot' => $afterBoot,
    'compilerAfterRender' => class_exists(\Pam\Native\Internal\PamPhpCompiler::class, false),
    'pluginTag' => \Pam\Native\TemplateRegistry::isCompiledComponent('acme-plugin-field'),
    'cache' => glob($root.'/.pam-native/components/*') ?: [],
], JSON_THROW_ON_ERROR), "\n";
