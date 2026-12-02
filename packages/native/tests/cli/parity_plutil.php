<?php

declare(strict_types=1);

/*
 * `plutil` for the CLI parity harness (Linux has none): the two conversions
 * the CLIs run, between XML property lists and JSON.
 *
 *   plutil -convert json -o - <file>   prints the list as JSON
 *   plutil -convert xml1 <file>        rewrites a JSON or XML list as XML
 */

$arguments = array_slice($argv, 1);
if (($arguments[0] ?? '') !== '-convert') {
    fwrite(STDERR, "plutil stub: unsupported arguments\n");
    exit(1);
}
if (($arguments[1] ?? '') === 'json' && ($arguments[2] ?? '') === '-o' && ($arguments[3] ?? '') === '-' && isset($arguments[4])) {
    $value = plutil_load($arguments[4]);
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit(0);
}
if (($arguments[1] ?? '') === 'xml1' && isset($arguments[2])) {
    $value = plutil_load($arguments[2]);
    file_put_contents($arguments[2], "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE plist PUBLIC \"-//Apple//DTD PLIST 1.0//EN\" \"http://www.apple.com/DTDs/PropertyList-1.0.dtd\">\n<plist version=\"1.0\">\n"
        . plutil_xml($value, '') . "</plist>\n");
    exit(0);
}
fwrite(STDERR, "plutil stub: unsupported arguments\n");
exit(1);

function plutil_fail(string $file, string $message): never
{
    fwrite(STDERR, $file . ': Property List error: ' . $message . "\n");
    exit(1);
}

function plutil_load(string $file): mixed
{
    $contents = @file_get_contents($file);
    if ($contents === false) {
        plutil_fail($file, 'The file couldn’t be opened because there is no such file.');
    }
    if (str_starts_with(ltrim($contents), '<')) {
        $document = new DOMDocument();
        if (!@$document->loadXML($contents, LIBXML_NONET) || $document->documentElement?->nodeName !== 'plist') {
            plutil_fail($file, 'Unexpected character at line 1');
        }
        foreach ($document->documentElement->childNodes as $node) {
            if ($node instanceof DOMElement) {
                return plutil_node($file, $node);
            }
        }
        return new stdClass();
    }
    $value = json_decode($contents);
    if (json_last_error() !== JSON_ERROR_NONE) {
        plutil_fail($file, 'Unexpected character at line 1');
    }

    return $value;
}

function plutil_node(string $file, DOMElement $node): mixed
{
    $children = array_values(array_filter(iterator_to_array($node->childNodes), static fn ($child): bool => $child instanceof DOMElement));
    switch ($node->nodeName) {
        case 'dict':
            $object = new stdClass();
            for ($index = 0; $index < count($children); $index += 2) {
                if ($children[$index]->nodeName !== 'key' || !isset($children[$index + 1])) {
                    plutil_fail($file, 'Encountered unexpected element in dictionary');
                }
                $object->{$children[$index]->textContent} = plutil_node($file, $children[$index + 1]);
            }
            return $object;
        case 'array':
            return array_map(static fn (DOMElement $child): mixed => plutil_node($file, $child), $children);
        case 'string':
            return $node->textContent;
        case 'integer':
            return (int) $node->textContent;
        case 'real':
            return (float) $node->textContent;
        case 'true':
            return true;
        case 'false':
            return false;
        default:
            plutil_fail($file, 'invalid object in plist for destination format');
    }
}

function plutil_xml(mixed $value, string $indent): string
{
    $escape = static fn (string $text): string => htmlspecialchars($text, ENT_NOQUOTES | ENT_XML1, 'UTF-8');
    if ($value instanceof stdClass) {
        $entries = get_object_vars($value);
        if ($entries === []) {
            return $indent . "<dict/>\n";
        }
        ksort($entries, SORT_STRING);
        $xml = $indent . "<dict>\n";
        foreach ($entries as $key => $item) {
            $xml .= $indent . "\t<key>" . $escape((string) $key) . "</key>\n" . plutil_xml($item, $indent . "\t");
        }
        return $xml . $indent . "</dict>\n";
    }
    if (is_array($value)) {
        if ($value === []) {
            return $indent . "<array/>\n";
        }
        $xml = $indent . "<array>\n";
        foreach ($value as $item) {
            $xml .= plutil_xml($item, $indent . "\t");
        }
        return $xml . $indent . "</array>\n";
    }

    return $indent . match (true) {
        is_bool($value) => $value ? '<true/>' : '<false/>',
        is_int($value) => '<integer>' . $value . '</integer>',
        is_float($value) => '<real>' . var_export($value, true) . '</real>',
        default => '<string>' . $escape((string) $value) . '</string>',
    } . "\n";
}
