<?php

declare(strict_types=1);

use Pam\Native\Internal\PamPhpCompiler;
use Pam\Native\Internal\TemplateRenderer;

// Components precompiled into the bundle (build time) are relocatable and
// fingerprint-validated: an installed copy at another path boots without
// compiling; an edited component (hot reload) compiles as before.
$prebuiltRoot = sys_get_temp_dir().'/pam-native-prebuilt-'.getmypid();
$prebuiltCopy = $prebuiltRoot.'-installed';
foreach ([$prebuiltRoot, $prebuiltCopy] as $prebuiltDirectory) {
    if (is_dir($prebuiltDirectory)) {
        exec('rm -rf '.escapeshellarg($prebuiltDirectory));
    }
}
mkdir($prebuiltRoot.'/src/Components', 0o755, true);
file_put_contents($prebuiltRoot.'/composer.json', "{}\n");
file_put_contents($prebuiltRoot.'/src/app.css', "Text { font-size: 13px; }\n");
$prebuiltSource = <<<'PAM'
<?php

declare(strict_types=1);

namespace Pam\Native\Tests\Prebuilt;

use Pam\Native\Component;

final class Badge extends Component
{
    public function __construct(public string $label = 'New', public bool $active = true)
    {
    }
}
?>

<template>
    <View :class="['badge', 'badge-active' => $active]">
        <Text class="badge-label">{{ $label }}</Text>
    </View>
</template>

<style scoped>
    .badge { padding: 4px; }
    .badge-active { background-color: #1B7A4E; }
    .badge-label { color: #FFFFFF; }
</style>
PAM;
file_put_contents($prebuiltRoot.'/src/Components/Badge.pam.php', $prebuiltSource);
$prebuiltCount = PamPhpCompiler::prebuild($prebuiltRoot, $prebuiltRoot.'/src');
$prebuiltFiles = glob($prebuiltRoot.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/*') ?: [];
$prebuiltText = implode("\n", array_map(static fn (string $file): string => (string) file_get_contents($file), $prebuiltFiles));
$assert(
    $prebuiltCount === 1
        && $prebuiltFiles === [$prebuiltRoot.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/'.PamPhpCompiler::PREBUILT_PACK]
        && str_starts_with($prebuiltText, 'PNC1')
        && !str_contains($prebuiltText, $prebuiltRoot),
    'Prebuilt components must be written as one pack file with project-relative identities.',
);
exec('cp -R '.escapeshellarg($prebuiltRoot).' '.escapeshellarg($prebuiltCopy));
$installedCache = $prebuiltCopy.'/.cache';
$installedComponents = PamPhpCompiler::compileDirectory($prebuiltCopy.'/src', $installedCache);
$installedComponent = $installedComponents[0] ?? null;
$assert(
    $installedComponent !== null
        && str_starts_with($installedComponent->classFile, $prebuiltCopy.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/.')
        && !is_file($installedComponent->classFile)
        && (glob($installedCache.'/*') ?: []) === []
        && $installedComponent->template->children[0]->source === $prebuiltCopy.'/src/Components/Badge.pam.php',
    'A relocated bundle must boot from its prebuilt components without compiling them.',
);
$installedElement = TemplateRenderer::render($installedComponent->template, null, ['active' => true, 'label' => 'Ok']);
PamPhpCompiler::materializePrebuilt($installedComponent->classFile);
require $installedComponent->classFile;
$assert(
    class_exists('Pam\\Native\\Tests\\Prebuilt\\Badge', false)
        && count(glob(dirname($installedComponent->classFile).'/*') ?: []) === 2
        && (glob($installedCache.'/*') ?: []) === [],
    'Prebuilt class and template files must be written from the pack on first use only.',
);
$assert(
    $installedElement->domClasses() === ['badge', 'badge-active'],
    'Prebuilt templates must render like freshly compiled ones.',
);
file_put_contents(
    $prebuiltCopy.'/src/Components/Badge.pam.php',
    str_replace('padding: 4px;', 'padding: 6px;', $prebuiltSource),
);
$editedComponents = PamPhpCompiler::compileDirectory($prebuiltCopy.'/src', $installedCache);
$assert(
    str_starts_with($editedComponents[0]->classFile, $installedCache.'/'),
    'An edited component must ignore its stale prebuilt copy and compile into the writable cache.',
);
// A read-only bundle (an iOS app) writes its component files under the
// runtime state directory instead, keeping only the current pack's files.
$readOnlyCopy = $prebuiltRoot.'-readonly';
$readOnlyState = $prebuiltRoot.'-state';
exec('rm -rf '.escapeshellarg($readOnlyCopy).' '.escapeshellarg($readOnlyState));
exec('cp -R '.escapeshellarg($prebuiltRoot).' '.escapeshellarg($readOnlyCopy));
mkdir($readOnlyState.'/prebuilt-components/stale-pack', 0o755, true);
chmod($readOnlyCopy.'/'.PamPhpCompiler::PREBUILT_DIRECTORY, 0o555);
$previousState = getenv('PAM_NATIVE_STATE_DIR');
putenv('PAM_NATIVE_STATE_DIR='.$readOnlyState);
try {
    $readOnlyComponent = PamPhpCompiler::compileDirectory($readOnlyCopy.'/src', $readOnlyCopy.'-cache')[0] ?? null;
    $readOnlyElement = $readOnlyComponent === null ? null
        : TemplateRenderer::render($readOnlyComponent->template, null, ['active' => false, 'label' => 'Ro']);
    $assert(
        $readOnlyComponent !== null
            && str_starts_with($readOnlyComponent->classFile, $readOnlyState.'/prebuilt-components/')
            && !is_dir($readOnlyState.'/prebuilt-components/stale-pack')
            && $readOnlyElement?->domClasses() === ['badge']
            && (glob($readOnlyCopy.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/.*', GLOB_ONLYDIR) ?: []) === [
                $readOnlyCopy.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/.',
                $readOnlyCopy.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/..',
            ],
        'A read-only bundle must write its prebuilt component files under the state directory.',
    );
} finally {
    putenv($previousState === false ? 'PAM_NATIVE_STATE_DIR' : 'PAM_NATIVE_STATE_DIR='.$previousState);
    chmod($readOnlyCopy.'/'.PamPhpCompiler::PREBUILT_DIRECTORY, 0o755);
    exec('rm -rf '.escapeshellarg($readOnlyCopy).' '.escapeshellarg($readOnlyCopy.'-cache').' '.escapeshellarg($readOnlyState));
}
// A staged application bundle (manifest.sha256 at its root, written by the
// CLI with the pack) boots from the pack's own listing of its components:
// no walk of the source tree, no read or fingerprint of each source.
$packIndex = (static function (string $pack): array {
    $bytes = (string) file_get_contents($pack);
    $length = unpack('V', substr($bytes, 4, 4))[1];

    return json_decode(substr($bytes, 8, $length), true, 32, JSON_THROW_ON_ERROR);
})($prebuiltRoot.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/'.PamPhpCompiler::PREBUILT_PACK);
$assert(
    ($packIndex['sources'] ?? null) === ['src/Components/Badge.pam.php'],
    'The prebuilt pack must list every component source of the bundle.',
);
$stagedCopy = $prebuiltRoot.'-staged';
exec('rm -rf '.escapeshellarg($stagedCopy));
exec('cp -R '.escapeshellarg($prebuiltRoot).' '.escapeshellarg($stagedCopy));
file_put_contents($stagedCopy.'/manifest.sha256', "staged\n");
chmod($stagedCopy.'/src/Components/Badge.pam.php', 0o000);
try {
    $stagedComponent = PamPhpCompiler::compileDirectory($stagedCopy.'/src', $stagedCopy.'/.cache')[0] ?? null;
    $assert(
        $stagedComponent !== null
            && $stagedComponent->className === 'Pam\\Native\\Tests\\Prebuilt\\Badge'
            && str_starts_with($stagedComponent->classFile, $stagedCopy.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/.')
            && (glob($stagedCopy.'/.cache/*') ?: []) === [],
        'A staged bundle must boot from its pack listing without reading its component sources.',
    );
} finally {
    chmod($stagedCopy.'/src/Components/Badge.pam.php', 0o644);
    exec('rm -rf '.escapeshellarg($stagedCopy));
}
// Release builds prebuild strict (PAM_NATIVE_STRICT=1): that cache must
// serve strict (production) and lenient (development) runtimes alike, while a
// lenient cache only serves lenient runtimes (strict ones recompile).
$strictnessRoot = $prebuiltRoot.'-strictness';
$previousMode = getenv('PAM_NATIVE_MODE');
$previousStrict = getenv('PAM_NATIVE_STRICT');
$bootsFromPack = static function (string $root): bool {
    $component = PamPhpCompiler::compileDirectory($root.'/src', $root.'/.cache')[0] ?? null;
    $booted = $component !== null
        && str_starts_with($component->classFile, $root.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/.')
        && (glob($root.'/.cache/*') ?: []) === [];
    exec('rm -rf '.escapeshellarg($root.'/.cache'));

    return $booted;
};
try {
    putenv('PAM_NATIVE_MODE');
    $variants = [];
    foreach (['strict' => true, 'lenient' => false] as $label => $strictBuild) {
        $root = $strictnessRoot.'-'.$label;
        exec('rm -rf '.escapeshellarg($root));
        exec('cp -R '.escapeshellarg($prebuiltRoot).' '.escapeshellarg($root));
        exec('rm -rf '.escapeshellarg($root.'/'.PamPhpCompiler::PREBUILT_DIRECTORY));
        putenv($strictBuild ? 'PAM_NATIVE_STRICT=1' : 'PAM_NATIVE_STRICT');
        PamPhpCompiler::prebuild($root, $root.'/src');
        putenv('PAM_NATIVE_STRICT');
        $development = $bootsFromPack($root);
        putenv('PAM_NATIVE_MODE=production');
        $production = $bootsFromPack($root);
        putenv('PAM_NATIVE_MODE');
        $variants[$label] = [$development, $production];
        exec('rm -rf '.escapeshellarg($root));
    }
    $assert(
        $variants === ['strict' => [true, true], 'lenient' => [true, false]],
        'A strict-validated prebuilt cache must serve every mode; a lenient one only development.',
    );
} finally {
    putenv($previousMode === false ? 'PAM_NATIVE_MODE' : 'PAM_NATIVE_MODE='.$previousMode);
    putenv($previousStrict === false ? 'PAM_NATIVE_STRICT' : 'PAM_NATIVE_STRICT='.$previousStrict);
}
// A release launch registers a staged bundle's components without loading
// the compiler (board #890: 220 KB of opcode cache on the launch path): the
// pack listing and metadata are read by PrebuiltComponents, a component's
// files are written from the pack on first use. A component the pack does not
// serve still compiles, through the compiler, as before.
$bootRoot = $prebuiltRoot.'-boot';
$previousBootMode = getenv('PAM_NATIVE_MODE');
$previousBootStrict = getenv('PAM_NATIVE_STRICT');
$bootChild = static function (string $root): array {
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/prebuilt_boot_child.php')
        .' '.escapeshellarg($root.'/src').' '.escapeshellarg($root.'/.cache').' 2>&1';
    exec($command, $lines, $status);
    $output = implode("\n", $lines);
    if ($status !== 0) {
        throw new RuntimeException("Prebuilt boot child failed ({$status}): {$output}");
    }

    return json_decode((string) end($lines), true, 8, JSON_THROW_ON_ERROR);
};
try {
    exec('rm -rf '.escapeshellarg($bootRoot));
    exec('cp -R '.escapeshellarg($prebuiltRoot).' '.escapeshellarg($bootRoot));
    exec('rm -rf '.escapeshellarg($bootRoot.'/'.PamPhpCompiler::PREBUILT_DIRECTORY));
    putenv('PAM_NATIVE_STRICT=1');
    PamPhpCompiler::prebuild($bootRoot, $bootRoot.'/src');
    putenv('PAM_NATIVE_STRICT');
    file_put_contents($bootRoot.'/manifest.sha256', "staged\n");
    putenv('PAM_NATIVE_MODE=production');

    $packed = $bootChild($bootRoot);
    $assert(
        $packed['compilerAfterBoot'] === false
            && $packed['compilerAfterRender'] === false
            && $packed['tag'] === true
            && $packed['classes'] === ['badge', 'badge-active']
            && $packed['cache'] === [],
        'A staged bundle must boot and render its prebuilt components without loading the compiler: '.json_encode($packed),
    );

    // A component added after the build is not in the pack: the directory
    // falls back to the compiler, which serves the packed one from the pack
    // and compiles only the new one.
    file_put_contents($bootRoot.'/src/Components/Extra.pam.php', str_replace(
        ['final class Badge', "'New'"],
        ['final class Extra', "'Extra'"],
        $prebuiltSource,
    ));
    $packIndexPath = $bootRoot.'/'.PamPhpCompiler::PREBUILT_DIRECTORY.'/'.PamPhpCompiler::PREBUILT_PACK;
    $packBytes = (string) file_get_contents($packIndexPath);
    $packLength = unpack('V', substr($packBytes, 4, 4))[1];
    $packIndexData = json_decode(substr($packBytes, 8, $packLength), true, 32, JSON_THROW_ON_ERROR);
    $packIndexData['sources'][] = 'src/Components/Extra.pam.php';
    $packEncoded = json_encode($packIndexData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    file_put_contents($packIndexPath, 'PNC1'.pack('V', strlen($packEncoded)).$packEncoded.substr($packBytes, 8 + $packLength));
    \Pam\Native\Internal\PrebuiltComponents::forget();
    $assert(
        \Pam\Native\Internal\PrebuiltComponents::directory($bootRoot.'/src') === null,
        'A directory with a component the pack does not serve must not boot from the pack alone.',
    );
    $mixed = $bootChild($bootRoot);
    $assert(
        $mixed['compilerAfterBoot'] === true
            && $mixed['tag'] === true
            && $mixed['classes'] === ['badge', 'badge-active']
            && count($mixed['cache']) > 0,
        'A component missing from the pack must compile into the cache while the packed ones still boot: '.json_encode($mixed),
    );
    $assert(
        \Pam\Native\Internal\PrebuiltComponents::directory($bootRoot.'/missing') === null
            && \Pam\Native\Internal\PrebuiltComponents::directory($prebuiltRoot.'/src') === null,
        'Only a staged bundle (manifest.sha256 and a pack listing) boots from the pack.',
    );
} finally {
    putenv($previousBootMode === false ? 'PAM_NATIVE_MODE' : 'PAM_NATIVE_MODE='.$previousBootMode);
    putenv($previousBootStrict === false ? 'PAM_NATIVE_STRICT' : 'PAM_NATIVE_STRICT='.$previousBootStrict);
    exec('rm -rf '.escapeshellarg($bootRoot));
}
foreach ([$prebuiltRoot, $prebuiltCopy] as $prebuiltDirectory) {
    exec('rm -rf '.escapeshellarg($prebuiltDirectory));
}
