<?php

declare(strict_types=1);

use Pam\Native\Internal\PamPhpCompiler;
use Pam\Native\Internal\PrebuiltComponents;
use Pam\Native\Plugin\PluginManager;

$assert ??= require __DIR__.'/arch_v2_bootstrap.php';

// Board #890: prebuild() packs the component libraries of installed plugins
// (vendor/<plugin>/components) relative to the application root, but every
// real plugin also has its own composer.json under vendor/. The pack lookup
// must resolve the staged bundle (manifest.sha256 + pam-prebuilt), not the
// plugin's own Composer root, or a release device compiles every plugin
// component on first launch and loads the compiler on every launch.
$pluginRoot = sys_get_temp_dir().'/pam-native-prebuilt-plugin-'.getmypid();
$pluginPackage = $pluginRoot.'/vendor/acme/fields';
$previousMode = getenv('PAM_NATIVE_MODE');
$previousStrict = getenv('PAM_NATIVE_STRICT');
try {
    exec('rm -rf '.escapeshellarg($pluginRoot));
    foreach ([$pluginRoot.'/src', $pluginPackage.'/components', $pluginRoot.'/vendor/composer'] as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create {$directory}.");
        }
    }
    file_put_contents($pluginRoot.'/composer.json', '{"name":"acme/app"}');
    file_put_contents($pluginPackage.'/composer.json', '{"name":"acme/fields"}');
    file_put_contents($pluginRoot.'/vendor/composer/installed.json', json_encode(['packages' => [[
        'name' => 'acme/fields',
        'install-path' => '../acme/fields',
        'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']],
    ]]], JSON_THROW_ON_ERROR));
    file_put_contents($pluginPackage.'/pam-native.plugin.json', json_encode([
        'version' => 1,
        'protocol' => \Pam\Native\Protocol::VERSION,
        'pamNative' => ['minimum' => '1.51.0', 'maximumExclusive' => '2.0.0'],
        'php' => ['components' => 'components'],
    ], JSON_THROW_ON_ERROR));
    $component = <<<'PAM'
<?php

declare(strict_types=1);

namespace NAMESPACE_;

use Pam\Native\Attributes\Prop;
use Pam\Native\Attributes\Tag;
use Pam\Native\Component;

#[Tag('TAG_')]
final class CLASS_ extends Component
{
    public function __construct(
        #[Prop] public readonly string $label = '',
    ) {
    }
}
?>

<template language="2">
    <Text>{{ $label }}</Text>
</template>
PAM;
    file_put_contents($pluginPackage.'/components/PluginField.pam', str_replace(
        ['NAMESPACE_', 'TAG_', 'CLASS_'],
        ['Acme\\Fields', 'acme-plugin-field', 'PluginField'],
        $component,
    ));
    file_put_contents($pluginRoot.'/src/AppCard.pam', str_replace(
        ['NAMESPACE_', 'TAG_', 'CLASS_'],
        ['App', 'AppCard', 'AppCard'],
        $component,
    ));

    PluginManager::reset();
    putenv('PAM_NATIVE_STRICT=1');
    $count = PamPhpCompiler::prebuild($pluginRoot, $pluginRoot.'/src');
    putenv('PAM_NATIVE_STRICT');
    PluginManager::reset();
    $assert($count === 2, "The prebuild must pack the app and the plugin component, got {$count}.");
    // Not staged yet (a development tree): the plugin's directory is the compiler's, and the
    // bundle root resolved for it here must not outlive forget() once the manifest exists.
    $assert(
        PrebuiltComponents::directory($pluginPackage.'/components') === null
            && PrebuiltComponents::bundleRoot($pluginPackage.'/components/PluginField.pam') === $pluginPackage,
        'A plugin component library outside a staged bundle must not be served by a pack.',
    );
    file_put_contents($pluginRoot.'/manifest.sha256', "staged\n");
    PrebuiltComponents::forget();
    $assert(
        PrebuiltComponents::directory($pluginPackage.'/components') !== null,
        'A plugin component library of a staged bundle must be served by the bundle pack.',
    );
    $assert(
        PrebuiltComponents::bundleRoot($pluginPackage.'/components/PluginField.pam') === $pluginRoot,
        'The bundle root of a plugin component is the staged application root.',
    );

    // An ancestor of a development tree (no manifest of its own) is never a
    // bundle: a shared temporary directory holding a manifest and a pack must
    // not serve classes to an application below it.
    $nested = $pluginRoot.'/nested/app';
    if (!mkdir($nested.'/src', 0o755, true)) {
        throw new RuntimeException("Cannot create {$nested}.");
    }
    file_put_contents($nested.'/composer.json', '{"name":"acme/nested"}');
    file_put_contents($nested.'/src/AppCard.pam', (string) file_get_contents($pluginRoot.'/src/AppCard.pam'));
    PrebuiltComponents::forget();
    $assert(
        PrebuiltComponents::bundleRoot($nested.'/src/AppCard.pam') === $nested
            && PrebuiltComponents::directory($nested.'/src') === null,
        'A pack above a development tree must not be served to it.',
    );
    // Nor is the application above a directory that is not shaped like an
    // installed package (<app>/vendor/<vendor>/<package>).
    $shallow = $pluginRoot.'/vendor/loose';
    mkdir($shallow.'/components', 0o755, true);
    file_put_contents($shallow.'/composer.json', '{"name":"acme/loose"}');
    $assert(
        PrebuiltComponents::bundleRoot($shallow.'/components/X.pam') === $shallow,
        'Only <app>/vendor/<vendor>/<package> defers to the application bundle.',
    );
    exec('rm -rf '.escapeshellarg($pluginRoot.'/nested').' '.escapeshellarg($shallow));
    PrebuiltComponents::forget();

    putenv('PAM_NATIVE_MODE=production');
    exec(
        escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/prebuilt_plugin_boot_child.php')
            .' '.escapeshellarg($pluginRoot).' 2>&1',
        $lines,
        $status,
    );
    if ($status !== 0) {
        throw new RuntimeException("Prebuilt plugin boot child failed ({$status}): ".implode("\n", $lines));
    }
    $booted = json_decode((string) end($lines), true, 8, JSON_THROW_ON_ERROR);
    $assert(
        $booted['compilerAfterBoot'] === false
            && $booted['compilerAfterRender'] === false
            && $booted['pluginTag'] === true
            && $booted['cache'] === [],
        'A staged bundle must boot its plugin components from the pack without the compiler: '.json_encode($booted),
    );
} finally {
    putenv($previousMode === false ? 'PAM_NATIVE_MODE' : 'PAM_NATIVE_MODE='.$previousMode);
    putenv($previousStrict === false ? 'PAM_NATIVE_STRICT' : 'PAM_NATIVE_STRICT='.$previousStrict);
    PluginManager::reset();
    PrebuiltComponents::forget();
    exec('rm -rf '.escapeshellarg($pluginRoot));
}

echo "PREBUILT_PLUGIN_COMPONENTS_OK pack-root=bundle compiler=no device-compile=0\n";
