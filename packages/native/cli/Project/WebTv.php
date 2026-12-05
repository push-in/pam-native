<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * Web TV targets (`web_tv.rs`): Samsung Tizen and LG webOS run HTML/JS apps,
 * so `tizen:*`, `webos:*` and `web:build` compile the PHP app to a static
 * build with `pushinbr/pam-native-web`, then hand it to the vendor tools
 * (`tizen`, `ares-*`). The same compiler writes the web build 32-bit Android
 * TVs run (PamWebActivity) into the APK assets.
 */
final class WebTv
{
    /** `web_tv::run` for `<target>:<action>`. */
    public static function run(string $command, array $arguments): int
    {
        [$target, $action] = str_contains($command, ':') ? explode(':', $command, 2) : [$command, 'build'];
        $options = self::parse($arguments);
        $dist = self::build($target, $options);
        switch ($target . ':' . $action) {
            case 'tizen:package':
                self::tizenPackage($options, $dist);
                return 0;
            case 'webos:package':
                self::webosPackage($options, $dist);
                return 0;
            case 'tizen:run':
                $package = self::tizenPackage($options, $dist);
                $id = self::tizenApplicationId($dist);
                $device = $options['device'] === null ? [] : ['-s', $options['device']];
                self::tool('tizen', ['install', '-n', $package, ...$device]);
                self::tool('tizen', ['run', '-p', $id, ...$device]);
                return 0;
            case 'webos:run':
                $package = self::webosPackage($options, $dist);
                $id = self::webosApplicationId($dist);
                $device = $options['device'] === null ? [] : ['--device', $options['device']];
                self::tool('ares-install', [...$device, $package]);
                self::tool('ares-launch', [...$device, $id]);
                return 0;
        }
        if ($action === 'build') {
            return 0;
        }
        throw new Failure('unknown web TV command ' . Rust::debug($command));
    }

    /** @return array{project: string, out: ?string, device: ?string, sign: ?string} */
    private static function parse(array $arguments): array
    {
        $sign = getenv('PAM_TIZEN_SIGN');
        $options = ['project' => '.', 'out' => null, 'device' => null, 'sign' => is_string($sign) && $sign !== '' && preg_match('//u', $sign) === 1 ? $sign : null];
        $project = null;
        $arguments = array_values($arguments);
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            $text = Rust::lossy($argument);
            $value = static function () use ($arguments, &$index, $text): string {
                if (!isset($arguments[$index + 1])) {
                    throw new Failure($text . ' needs a value');
                }
                return $arguments[++$index];
            };
            if ($text === '--out') {
                $options['out'] = $value();
            } elseif ($text === '--device') {
                $options['device'] = Rust::lossy($value());
            } elseif ($text === '--sign') {
                $options['sign'] = Rust::lossy($value());
            } elseif (str_starts_with($text, '--')) {
                throw new Failure('unknown option ' . $text);
            } elseif ($project === null) {
                $project = $argument;
            } else {
                throw new Failure('unexpected argument ' . $text);
            }
        }
        if ($project !== null) {
            $options['project'] = $project;
        }

        return $options;
    }

    /** Compiles the app to `dist/<target>` (or `--out`) and returns that directory. */
    private static function build(string $target, array $options): string
    {
        $project = Fs::canonicalize($options['project'], $error);
        if ($project === null) {
            throw new Failure('cannot open ' . Fs::display($options['project']) . ': ' . $error);
        }
        $manifest = Fs::readToString(Fs::join($project, 'pam-native.json'), $error);
        if ($manifest === null) {
            throw new Failure('cannot read pam-native.json: ' . $error);
        }
        if ($target !== 'web' && !str_contains($manifest, '"' . $target . '"')) {
            fwrite(STDERR, 'PAM Native warning: "' . $target . '" is not in pam-native.json targets; add it with `pam add target ' . $target . "`\n");
        }
        $dist = $options['out'] ?? Fs::join(Fs::join($project, 'dist'), $target);
        $compiler = self::compiler($project)
            ?? throw new Failure('the web compiler is missing; run `pam composer require --dev pushinbr/pam-native-web`');
        $error = self::compile($compiler, $project, $target, $dist);
        if ($error !== null) {
            throw new Failure($error);
        }

        return $dist;
    }

    private static function artifacts(array $options): string
    {
        $directory = Fs::join($options['project'], 'artifacts');
        $error = Fs::makeDirAll($directory);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($directory) . ': ' . $error);
        }

        return Fs::canonicalize($directory, $error) ?? throw new Failure((string) $error);
    }

    /** Signs and zips the build into `artifacts/<name>.wgt` with the Tizen CLI. */
    private static function tizenPackage(array $options, string $dist): string
    {
        $output = self::artifacts($options);
        $before = self::wgtFiles($output);
        self::tool('tizen', ['package', '-t', 'wgt', ...($options['sign'] === null ? [] : ['-s', $options['sign']]), '-o', $output, '--', $dist]);
        $package = null;
        foreach (self::wgtFiles($output) as $entry) {
            if (!in_array($entry, $before, true)) {
                $package = $entry[0];
                break;
            }
        }
        if ($package === null) {
            throw new Failure('tizen package did not write a .wgt');
        }
        // The Tizen CLI names it after the app name; sdb cannot push names with spaces.
        $id = self::tizenApplicationId($dist);
        $named = Fs::join($output, explode('.', $id)[0] . '.wgt');
        error_clear_last();
        if (!@rename($package, $named)) {
            throw new Failure('cannot rename the .wgt: ' . Fs::lastError($named));
        }
        echo 'Packaged ' . Fs::display($named) . "\n";

        return $named;
    }

    /**
     * `.wgt` files with what identifies their version (Rust compares the
     * nanosecond mtime; PHP only has seconds, so inode and size join it).
     *
     * @return list<array{0: string, 1: ?array}>
     */
    private static function wgtFiles(string $directory): array
    {
        $files = [];
        foreach (Fs::readDir($directory) ?? [] as $name) {
            $path = Fs::join($directory, $name);
            if (Fs::extension($path) === 'wgt') {
                clearstatcache(true, $path);
                $stat = @stat($path);
                $files[] = [$path, $stat === false ? null : [$stat['mtime'], $stat['ino'], $stat['size']]];
            }
        }

        return $files;
    }

    /** Packs the build into `artifacts/<id>_<version>_all.ipk` with ares-package. */
    private static function webosPackage(array $options, string $dist): string
    {
        $output = self::artifacts($options);
        self::tool('ares-package', ['-o', $output, $dist]);
        $appinfo = self::appinfo($dist);
        $field = static fn (string $key): string => $appinfo instanceof JsonObject && is_string($appinfo->get($key)) ? $appinfo->get($key) : '';
        $package = Fs::join($output, $field('id') . '_' . $field('version') . '_all.ipk');
        echo 'Packaged ' . Fs::display($package) . "\n";

        return $package;
    }

    private static function appinfo(string $dist): mixed
    {
        $text = Fs::readToString(Fs::join($dist, 'appinfo.json'), $error);
        if ($text === null) {
            throw new Failure((string) $error);
        }
        try {
            return Deserializer::fromStr($text, Type::value());
        } catch (JsonError $error) {
            throw new Failure($error->getMessage());
        }
    }

    private static function tizenApplicationId(string $dist): string
    {
        $config = Fs::readToString(Fs::join($dist, 'config.xml'), $error);
        if ($config === null) {
            throw new Failure((string) $error);
        }
        $parts = explode('<tizen:application id="', $config);
        if (!isset($parts[1])) {
            throw new Failure('config.xml has no tizen:application id');
        }

        return explode('"', $parts[1])[0];
    }

    private static function webosApplicationId(string $dist): string
    {
        $appinfo = self::appinfo($dist);
        $id = $appinfo instanceof JsonObject ? $appinfo->get('id') : null;
        if (!is_string($id)) {
            throw new Failure('appinfo.json has no id');
        }

        return $id;
    }

    private static function tool(string $name, array $arguments): void
    {
        $status = Process::status($name, $arguments);
        if (is_string($status)) {
            $install = $name === 'tizen'
                ? 'install the Tizen Studio CLI and put tizen-studio/tools/ide/bin on PATH'
                : 'install the webOS CLI (npm install -g @webos-tools/cli)';
            throw new Failure('cannot start ' . $name . ': ' . $status . '; ' . $install);
        }
        if ($status !== 0) {
            throw new Failure($name . ' exited with ' . Rust::exitStatus($status));
        }
    }

    /** `android_fallback`: false when the project has no web compiler. */
    public static function androidFallback(string $project, string $assets): bool
    {
        self::removeAndroidFallback($assets);
        $out = Fs::join($assets, 'pam-web');
        $compiler = self::compiler($project);
        if ($compiler === null) {
            fwrite(STDERR, "PAM Native: 32-bit Android TVs (armeabi-v7a) need the web build; add it with `pam composer require --dev pushinbr/pam-native-web`\n");
            return false;
        }
        $error = self::compile($compiler, $project, 'web', $out);
        if ($error !== null) {
            // The native APK still builds; only 32-bit TVs are left out.
            fwrite(STDERR, 'PAM Native warning: no 32-bit Android TV build (' . $error . "); the APK is 64-bit only\n");
            self::removeAndroidFallback($assets);
            return false;
        }

        return true;
    }

    public static function removeAndroidFallback(string $assets): void
    {
        $out = Fs::join($assets, 'pam-web');
        if (file_exists($out)) {
            $error = Fs::removeDirAll($out);
            if ($error !== null) {
                throw new Failure('cannot remove ' . Fs::display($out) . ': ' . $error);
            }
        }
    }

    /** The compiler's error, or null when it built `$out`. */
    private static function compile(string $compiler, string $project, string $target, string $out): ?string
    {
        $status = Process::status(HostPhp::program(), [$compiler, 'build', $project, '--target', $target, '--out', $out], false, null, HostPhp::environment());
        if (is_string($status)) {
            return 'cannot start the web compiler: ' . $status;
        }

        return $status === 0 ? null : 'the web compiler exited with ' . Rust::exitStatus($status);
    }

    /** PAM_NATIVE_WEB, the project's `vendor/bin/pam-native-web`, else the SDK copy. */
    private static function compiler(string $project): ?string
    {
        $candidates = [Fs::join($project, 'vendor/bin/pam-native-web')];
        $configured = getenv('PAM_NATIVE_WEB');
        if (is_string($configured)) {
            array_unshift($candidates, $configured);
        }
        $sdk = dirname(__DIR__, 3) . '/web';
        if (is_file($sdk . '/vendor/autoload.php')) {
            $candidates[] = $sdk . '/bin/pam-native-web';
        }
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
