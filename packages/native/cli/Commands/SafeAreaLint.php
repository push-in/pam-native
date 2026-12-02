<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Project\LayoutHelper;
use Pam\Native\Cli\Project\Tools;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * `safe-area-lint <frame>...`: lays recorded render frames out on the C
 * engine with system-bar insets and reports content that ends inside them.
 */
final class SafeAreaLint
{
    private const array POLICIES = ['in-window' => 0, 'system' => 1, 'edge-to-edge' => 2];
    private const array EDGES = ['left', 'top', 'right', 'bottom'];

    /** @param list<string> $arguments */
    public static function parse(array $arguments): array
    {
        $options = [
            'frames' => [],
            'width' => 360.0,
            'height' => 780.0,
            'insets' => [],
            'policy' => self::POLICIES['edge-to-edge'],
            'json' => false,
            'explicit_only' => false,
        ];
        $count = count($arguments);
        for ($index = 0; $index < $count; $index++) {
            $argument = $arguments[$index];
            $text = Rust::lossy($argument);
            $value = static function (string $name) use ($arguments, &$index): string {
                $index++;
                if (!array_key_exists($index, $arguments)) {
                    throw new Failure($name . ' requires a value');
                }

                return Rust::lossy($arguments[$index]);
            };
            switch ($text) {
                case '--viewport':
                    $raw = $value('--viewport');
                    $cut = strpos($raw, 'x');
                    if ($cut === false) {
                        throw new Failure('--viewport expects WIDTHxHEIGHT');
                    }
                    $options['width'] = self::parseF32(substr($raw, 0, $cut)) ?? throw new Failure('invalid viewport width');
                    $options['height'] = self::parseF32(substr($raw, $cut + 1)) ?? throw new Failure('invalid viewport height');
                    break;
                case '--insets':
                    $parts = [];
                    foreach (explode(',', $value('--insets')) as $part) {
                        $parts[] = self::parseF32(Tools::trim($part)) ?? throw new Failure('--insets expects left,top,right,bottom');
                    }
                    if (count($parts) !== 4) {
                        throw new Failure('--insets expects four values');
                    }
                    $options['insets'][] = $parts;
                    break;
                case '--policy':
                    $policy = $value('--policy');
                    $options['policy'] = self::POLICIES[$policy] ?? throw new Failure('unknown --policy ' . Rust::debug($policy));
                    break;
                case '--json':
                    $options['json'] = true;
                    break;
                case '--explicit-only':
                    $options['explicit_only'] = true;
                    break;
                default:
                    if (str_starts_with($text, '--')) {
                        throw new Failure('unknown option ' . $text);
                    }
                    $options['frames'][] = $argument;
            }
        }
        if ($options['frames'] === []) {
            throw new Failure('safe-area-lint requires at least one frame file');
        }
        if ($options['insets'] === []) {
            $options['insets'] = [[0.0, 24.0, 0.0, 48.0], [0.0, 24.0, 0.0, 24.0]];
        }

        return $options;
    }

    /** Rust `str::parse::<f32>()`: the value, or null when the text is not a float. */
    public static function parseF32(string $text): ?float
    {
        if (preg_match('/^[+-]?(?:inf|infinity|nan)$/Di', $text) === 1) {
            $negative = str_starts_with($text, '-');
            if (stripos($text, 'nan') !== false) {
                return NAN;
            }
            return $negative ? -INF : INF;
        }
        if (preg_match('/^[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $text) !== 1) {
            return null;
        }

        return Rust::toF32((float) $text);
    }

    public static function run(array $options): int
    {
        $frames = [];
        foreach ($options['frames'] as $path) {
            if (Fs::read($path, $error) === null) {
                throw new Failure(Rust::lossy($path) . ': ' . $error);
            }
            $frames[] = $path;
        }
        $failed = false;
        $json = [];
        $helper = null;
        foreach ($options['insets'] as $insets) {
            $helper ??= LayoutHelper::path();
            $violations = self::lint($helper, $frames, $options, $insets);
            $failed = $failed || $violations !== [];
            if ($options['json']) {
                $entries = [];
                foreach ($violations as $violation) {
                    $entries[] = '{"id":' . $violation['id'] . ',"kind":"' . $violation['node_kind'] . '","content":"' . $violation['content']
                        . '","edge":"' . self::EDGES[min($violation['edge'], 3)] . '","intrusion":' . Rust::fixed($violation['intrusion'], 1)
                        . ',"testId":' . ($violation['test_id'] === null ? 'null' : '"' . self::escape($violation['test_id']) . '"')
                        . ',"label":' . ($violation['label'] === null ? 'null' : '"' . self::escape($violation['label']) . '"') . '}';
                }
                $json[] = '{"insets":[' . implode(',', array_map(Rust::f32(...), $insets)) . '],"violations":[' . implode(',', $entries) . ']}';
                continue;
            }
            foreach ($violations as $violation) {
                echo 'insets [' . implode(', ', array_map(Rust::f32Debug(...), $insets)) . ']: node ' . $violation['id']
                    . ' (' . $violation['node_kind']
                    . ($violation['test_id'] === null ? '' : ' testId=' . $violation['test_id'])
                    . ($violation['label'] === null ? '' : ' "' . $violation['label'] . '"')
                    . ') ends ' . Rust::fixed($violation['intrusion'], 1) . ' pt inside the ' . self::EDGES[min($violation['edge'], 3)] . " inset\n";
            }
        }
        if ($options['json']) {
            echo '[' . implode(',', $json) . "]\n";
        } elseif (!$failed) {
            echo "safe-area-lint: no content inside the system-bar insets\n";
        }

        return $failed ? 1 : 0;
    }

    /**
     * Violations of the frame files under one inset configuration.
     *
     * @param list<string> $frames
     * @param list<float> $insets
     * @return list<array{id: string, node_kind: string, content: string, edge: int, intrusion: float, test_id: ?string, label: ?string}>
     */
    public static function lint(string $helper, array $frames, array $options, array $insets): array
    {
        $bits = static fn (float $value): string => bin2hex(strrev(pack('g', $value)));
        $output = Process::output($helper, [
            'safe-area-lint',
            $bits($options['width']),
            $bits($options['height']),
            (string) $options['policy'],
            $options['explicit_only'] ? '0' : '1',
            ...array_map($bits, $insets),
            ...$frames,
        ]);
        if (is_string($output)) {
            throw new Failure('cannot run ' . Fs::display($helper) . ': ' . $output);
        }
        if ($output['status'] !== 0) {
            throw new Failure('pam-native-layout failed: ' . Tools::trim(Rust::lossy($output['stderr'])));
        }
        $decode = static fn (string $hex): ?string => $hex === '-' ? null : ($hex === '""' ? '' : (string) hex2bin($hex));
        $violations = [];
        foreach (explode("\n", rtrim($output['stdout'], "\n")) as $line) {
            if ($line === '') {
                continue;
            }
            $fields = explode(' ', $line);
            if ($fields[0] === 'error') {
                $debug = (string) $decode($fields[2]);
                throw new Failure($fields[1] === '3' ? 'frame rejected: ' . $debug : $debug);
            }
            $intrusion = unpack('G', (string) hex2bin($fields[5]));
            $violations[] = [
                'id' => $fields[1],
                'node_kind' => $fields[2],
                'content' => $fields[3],
                'edge' => (int) $fields[4],
                'intrusion' => (float) ($intrusion[1] ?? 0.0),
                'test_id' => $decode($fields[6]),
                'label' => $decode($fields[7]),
            ];
        }

        return $violations;
    }

    /** JSON-ish escaping of the Rust lint: quotes, backslashes and control characters. */
    private static function escape(string $value): string
    {
        return (string) preg_replace_callback(
            '/["\\\\]|\p{Cc}/u',
            static fn (array $match): string => match ($match[0]) {
                '"' => '\\"',
                '\\' => '\\\\',
                default => sprintf('\\u%04x', Rust::codePoint($match[0])),
            },
            $value,
        );
    }
}

