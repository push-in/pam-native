<?php

declare(strict_types=1);

/*
 * Validates the templates written by the CLI generators (make:screen,
 * make:component, make:feature) against the default pamLab theme.
 *
 * Usage: php tests/generated_templates.php <generated project root>
 *
 * Every static class (class="..." and the string literals of a :class array)
 * must be a pamLab theme class or a built-in utility, and every generated
 * component must mount under the theme with only its required props and with
 * all of its props set, so conditional branches are rendered too. Every
 * generated component is also already in the layout `native:format` writes.
 * The CLI test generators_emit_templates_that_mount_with_the_default_theme runs it.
 */

use Pam\Native\App;
use Pam\Native\Internal\StyleUtilityCompiler;
use Pam\Native\Theme;
use Pam\Native\Tooling\PamFormatter;

$assert = require __DIR__.'/arch_v2_bootstrap.php';

$root = $argv[1] ?? null;
if (!is_string($root) || !is_dir($root.'/src')) {
    fwrite(STDERR, "Usage: php tests/generated_templates.php <generated project root>\n");
    exit(2);
}
$root = realpath($root) ?: $root;

$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file instanceof SplFileInfo && str_ends_with($file->getFilename(), '.pam')) {
        $files[] = $file->getPathname();
    }
}
sort($files);
$assert($files !== [], "No generated .pam files under {$root}/src.");

$theme = Theme::pamLab();
$known = static fn (string $class): bool => isset($theme->classes[$class])
    || StyleUtilityCompiler::compile($class) !== null;

$components = [];
foreach ($files as $file) {
    $source = (string) file_get_contents($file);
    $assert(PamFormatter::format($source, $file) === $source, "{$file} is not in the layout native:format writes.");
    $template = substr($source, (int) strpos($source, '<template'));
    $classes = [];
    preg_match_all('/(?<![:\w-])class="([^"]*)"/', $template, $static);
    foreach ($static[1] as $list) {
        foreach (preg_split('/\s+/', trim($list)) ?: [] as $class) {
            $classes[] = $class;
        }
    }
    preg_match_all('/:class="([^"]*)"/', $template, $bound);
    foreach ($bound[1] as $expression) {
        preg_match_all("/'([^']+)'/", $expression, $literals);
        foreach ($literals[1] as $class) {
            $classes[] = $class;
        }
    }
    $relative = substr($file, strlen($root) + 1);
    foreach (array_unique(array_filter($classes, static fn (string $class): bool => $class !== '')) as $class) {
        $assert($known($class), "{$relative} uses class \"{$class}\", which is neither a pamLab theme class nor a utility.");
    }

    preg_match('/^namespace\s+([^;]+);/m', $source, $namespace);
    preg_match('/^final\s+class\s+(\w+)/m', $source, $name);
    $assert(isset($namespace[1], $name[1]), "{$relative} must declare a namespaced final class.");
    $components[$relative] = $namespace[1].'\\'.$name[1];
}

App::theme($theme);
App::components($root.'/src', $root.'/.pam-native/generated-templates-test');

$sample = static function (ReflectionParameter $parameter): mixed {
    $type = $parameter->getType();
    $name = $type instanceof ReflectionNamedType ? $type->getName() : 'string';

    return match ($name) {
        'int' => 1,
        'float' => 1.5,
        'bool' => true,
        'array' => [],
        default => 'Example',
    };
};

foreach ($components as $relative => $className) {
    $constructor = (new ReflectionClass($className))->getConstructor();
    $parameters = $constructor?->getParameters() ?? [];
    $required = [];
    $full = [];
    foreach ($parameters as $parameter) {
        $full[$parameter->getName()] = $sample($parameter);
        if (!$parameter->isOptional()) {
            $required[$parameter->getName()] = $full[$parameter->getName()];
        }
    }
    foreach (['required props' => $required, 'all props' => $full] as $label => $props) {
        try {
            App::make($className, $props)->toElement();
        } catch (Throwable $error) {
            $assert(false, "{$relative} must mount under the pamLab theme with {$label}: ".$error->getMessage());
        }
    }
}

echo 'Generated templates OK ('.count($components)." components).\n";
