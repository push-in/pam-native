<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/** `make:screen`, `make:component`, `make:feature` and `make:native-view`. */
final class Generators
{
    /**
     * @param list<string> $arguments
     * @return array{name: string, project: string}
     */
    public static function parse(array $arguments): array
    {
        $name = $arguments[0] ?? throw new Failure('generator commands require a PascalCase name');
        if (preg_match('//u', $name) !== 1) {
            throw new Failure('generator names must be valid UTF-8');
        }
        if (!self::validName($name)) {
            throw new Failure('generator names must start with an uppercase ASCII letter and contain only letters or digits');
        }
        if (isset($arguments[2])) {
            throw new Failure('unexpected generator argument ' . Rust::lossy($arguments[2]));
        }

        return ['name' => $name, 'project' => $arguments[1] ?? '.'];
    }

    public static function validName(string $value): bool
    {
        return strlen($value) <= 80 && preg_match('/^[A-Z][A-Za-z0-9]*$/D', $value) === 1;
    }

    /** `MyHTTPClient2` -> `my-http-client2`. */
    public static function kebabCase(string $value): string
    {
        $output = '';
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];
            if ($character >= 'A' && $character <= 'Z') {
                $previous = $index > 0 ? $value[$index - 1] : '';
                $next = $index + 1 < $length ? $value[$index + 1] : '';
                $lower = static fn (string $byte): bool => $byte >= 'a' && $byte <= 'z';
                $upper = static fn (string $byte): bool => $byte >= 'A' && $byte <= 'Z';
                $digit = static fn (string $byte): bool => $byte >= '0' && $byte <= '9';
                if ($index > 0 && ($lower($previous) || $digit($previous) || ($upper($previous) && $lower($next)))) {
                    $output .= '-';
                }
                $output .= strtolower($character);
            } else {
                $output .= $character;
            }
        }

        return $output;
    }

    /** @param list<string> $paths */
    private static function ensureAvailable(array $paths): void
    {
        foreach ($paths as $path) {
            if (file_exists($path)) {
                throw new Failure('refusing to overwrite existing generated file ' . Fs::display($path));
            }
        }
    }

    private static function writeNewFile(string $path, string $contents): void
    {
        if (str_ends_with($path, '.pam')) {
            $contents = self::formatComponent($contents, $path);
        }
        $parent = dirname($path);
        Fs::createDirAll($parent);
        error_clear_last();
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new Failure('cannot create ' . Fs::display($path) . ': ' . Fs::lastError($path));
        }
        $written = fwrite($handle, $contents) === strlen($contents) && fflush($handle);
        fclose($handle);
        if (!$written) {
            throw new Failure('cannot write ' . Fs::display($path) . ': ' . Fs::errorText($path));
        }
    }

    /**
     * A generated component in the layout `native:format` writes, so that
     * `native:format --check` accepts it as generated. The CLI runs without
     * Composer's autoloader: the formatter and the template compiler it uses
     * load from this package's src/.
     */
    private static function formatComponent(string $contents, string $path): string
    {
        static $registered = false;
        if (!$registered) {
            $source = dirname(__DIR__, 2) . '/src/';
            spl_autoload_register(static function (string $class) use ($source): void {
                $prefix = 'Pam\\Native\\';
                if (!str_starts_with($class, $prefix) || str_starts_with($class, $prefix . 'Cli\\')) {
                    return;
                }
                $file = $source . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            });
            $registered = true;
        }

        return \Pam\Native\Tooling\PamFormatter::format($contents, Fs::display($path));
    }

    public static function screen(array $options): int
    {
        $project = Project::load($options['project']);
        $name = $options['name'];
        $path = Fs::join($project->root, 'src/Screens/' . $name . '.pam');
        self::ensureAvailable([$path]);
        self::writeNewFile($path, <<<PAM
            <?php

            declare(strict_types=1);

            namespace App\\Screens;

            use Pam\\Native\\Attributes\\Action;
            use Pam\\Native\\Attributes\\State;
            use Pam\\Native\\Component;

            final class {$name} extends Component
            {
                #[State]
                public int \$count = 0;

                #[Action]
                public function increment(): void
                {
                    \$this->count++;
                }
            }
            ?>

            <template language="2">
                <Screen>
                    <SafeAreaView class="flex-1 surface">
                        <Column class="flex-1 p-6 gap-4">
                            <Text class="text-primary" height="48" fontSize="28" fontWeight="700">{$name}</Text>
                            <Text class="text-muted" height="44">Native UI controlled by persistent PHP.</Text>
                            <Button class="accent" height="52" @press="increment" accessibilityLabel="{$name} counter">
                                Count: {{ \$count }}
                            </Button>
                        </Column>
                    </SafeAreaView>
                </Screen>
            </template>

            PAM);
        echo 'Created screen ' . Fs::display($path) . "\n";
        echo 'After App::components(...): App::make(App\\Screens\\' . $name . "::class)\n";

        return 0;
    }

    public static function component(array $options): int
    {
        $project = Project::load($options['project']);
        $name = $options['name'];
        $path = Fs::join($project->root, 'src/Components/' . $name . '.pam');
        self::ensureAvailable([$path]);
        self::writeNewFile($path, <<<PAM
            <?php

            declare(strict_types=1);

            namespace App\\Components;

            use Pam\\Native\\Component;
            use Pam\\Native\\Attributes\\Prop;

            final class {$name} extends Component
            {
                public function __construct(
                    #[Prop(required: true)] public readonly string \$title,
                    #[Prop] public readonly ?string \$subtitle = null,
                    #[Prop] public readonly bool \$elevated = false,
                ) {
                }
            }
            ?>

            <template language="2">
                <Column :class="['card', 'gap-2', 'elevation-2' => \$elevated]">
                    <Row class="items-center justify-between">
                        <Column>
                            <Text class="text-primary" height="32" fontSize="18" fontWeight="700">
                                {{ \$title }}
                            </Text>
                            <Text p-if="\$subtitle" class="text-muted" height="28">
                                {{ \$subtitle }}
                            </Text>
                        </Column>
                        <Slot name="action" />
                    </Row>
                    <Slot>
                        <Text class="text-muted" height="32">{$name} content</Text>
                    </Slot>
                </Column>
            </template>

            PAM);
        echo 'Created component ' . Fs::display($path) . "\n";
        echo 'Use it as <' . $name . " title=\"...\"> after App::components(__DIR__.'/src').\n";

        return 0;
    }

    public static function feature(array $options): int
    {
        $project = Project::load($options['project']);
        $name = $options['name'];
        $root = Fs::join($project->root, 'src/Features/' . $name);
        $screen = $root . '/' . $name . 'Screen.pam';
        $component = $root . '/' . $name . 'Summary.pam';
        $service = $root . '/' . $name . 'Service.php';
        $routes = $root . '/' . $name . 'Routes.php';
        $test = Fs::join($project->root, 'tests/Features/' . $name . 'ServiceTest.php');
        self::ensureAvailable([$screen, $component, $service, $routes, $test]);
        $namespace = 'App\\Features\\' . $name;
        $route = self::kebabCase($name);
        $files = [
            $screen => <<<PAM
                <?php

                declare(strict_types=1);

                namespace {$namespace};

                use Pam\\Native\\Attributes\\Action;
                use Pam\\Native\\Attributes\\State;
                use Pam\\Native\\Component;

                final class {$name}Screen extends Component
                {
                    #[State]
                    public int \$count = 0;

                    #[Action]
                    public function increment(): void
                    {
                        \$this->count = (new {$name}Service())->increment(\$this->count);
                    }
                }
                ?>

                <template language="2">
                    <Screen>
                        <SafeAreaView class="flex-1 surface">
                            <Column class="flex-1 p-6 gap-4">
                                <{$name}Summary :count="\$count" />
                                <Button @press="increment" accessibilityLabel="Increment {$name} counter">
                                    Increment
                                </Button>
                            </Column>
                        </SafeAreaView>
                    </Screen>
                </template>

                PAM,
            $component => <<<PAM
                <?php

                declare(strict_types=1);

                namespace {$namespace};

                use Pam\\Native\\Attributes\\Prop;
                use Pam\\Native\\Component;

                final class {$name}Summary extends Component
                {
                    public function __construct(
                        #[Prop(required: true)] public readonly int \$count,
                    ) {}
                }
                ?>

                <template language="2">
                    <Text>{$name}: {{ \$count }}</Text>
                </template>

                PAM,
            $service => <<<PHP
                <?php

                declare(strict_types=1);

                namespace {$namespace};

                final class {$name}Service
                {
                    public function increment(int \$current): int
                    {
                        return \$current + 1;
                    }
                }

                PHP,
            $routes => <<<PHP
                <?php

                declare(strict_types=1);

                namespace {$namespace};

                use Pam\\Native\\Routing\\Route;
                use Pam\\Native\\Routing\\RouteModule;

                final class {$name}Routes implements RouteModule
                {
                    public function register(): void
                    {
                        Route::screen('{$route}', {$name}Screen::class);
                    }
                }

                PHP,
            $test => <<<PHP
                <?php

                declare(strict_types=1);

                namespace Tests\\Features;

                use {$namespace}\\{$name}Service;
                use PHPUnit\\Framework\\TestCase;

                final class {$name}ServiceTest extends TestCase
                {
                    public function testIncrementAddsOne(): void
                    {
                        self::assertSame(1, (new {$name}Service())->increment(0));
                    }
                }

                PHP,
        ];
        foreach ($files as $path => $contents) {
            self::writeNewFile((string) $path, $contents);
            echo 'Created ' . Fs::display((string) $path) . "\n";
        }
        echo 'Register with Route::module(new ' . $namespace . '\\' . $name . "Routes()) inside your stack.\n";

        return 0;
    }

    public static function nativeView(array $options): int
    {
        $project = Project::load($options['project']);
        $name = $options['name'];
        $binding = self::kebabCase($name);
        $package = $project->manifest['application_id'] . '.views';
        $className = $name . 'Factory';
        $qualified = $package . '.' . $className;
        $sourcePath = Fs::join($project->root, 'android/src/main/kotlin/' . str_replace('.', '/', $package) . '/' . $className . '.kt');
        self::ensureAvailable([$sourcePath]);
        $manifestPath = Fs::join($project->root, Project::MANIFEST_NAME);
        $contents = Fs::readToString($manifestPath, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($manifestPath) . ': ' . $error);
        }
        try {
            $manifest = Deserializer::fromStr($contents, Type::value());
        } catch (JsonError $error) {
            throw new Failure('invalid ' . Fs::display($manifestPath) . ': ' . $error->getMessage());
        }
        $views = Inspect::member($manifest, 'views');
        if (!is_array($views)) {
            throw new Failure('pam-native.json must contain a views array');
        }
        foreach ($views as $view) {
            if (Inspect::member($view, 'name') === $binding || Inspect::member($view, 'class') === $qualified) {
                throw new Failure('native view ' . Rust::debug($binding) . ' or class ' . Rust::debug($qualified) . ' is already registered');
            }
        }
        $views[] = JsonObject::sorted([['name', $binding], ['class', $qualified]]);
        assert($manifest instanceof JsonObject);
        $manifest->set('views', $views);
        $nextManifest = Writer::pretty($manifest) . "\n";
        self::writeNewFile($sourcePath, <<<KOTLIN
            package {$package}

            import android.content.Context
            import android.graphics.Color
            import android.view.View
            import android.widget.TextView
            import dev.pam.nativeapp.protocol.WireValue
            import dev.pam.nativeapp.views.NativeViewFactory

            class {$className}(
                @Suppress("UNUSED_PARAMETER") context: Context,
            ) : NativeViewFactory {
                override fun create(
                    context: Context,
                    emit: (ByteArray) -> Unit,
                ): View = TextView(context).apply {
                    setTextColor(Color.WHITE)
                    setBackgroundColor(0xFF1E293B.toInt())
                    textSize = 16f
                    text = "{$name}"
                }

                override fun update(
                    view: View,
                    properties: Map<String, WireValue>,
                ) {
                    val label = (properties["label"] as? WireValue.Text)?.value ?: "{$name}"
                    (view as TextView).text = label
                    view.isEnabled = (properties["enabled"] as? WireValue.Flag)?.value ?: true
                }
            }

            KOTLIN);
        try {
            Fs::writeAtomic($manifestPath, $nextManifest);
        } catch (Failure $failure) {
            @unlink($sourcePath);
            throw $failure;
        }
        echo 'Created ' . Fs::display($sourcePath) . "\n";
        echo 'Registered <Native name="' . $binding . '" :properties="$props" /> in ' . Fs::display($manifestPath) . "\n";

        return 0;
    }
}
