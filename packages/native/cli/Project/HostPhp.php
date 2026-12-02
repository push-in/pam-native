<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Support\Process;

/** The host PHP that compiles routes and components (`host_php`). */
final class HostPhp
{
    public static function program(): string
    {
        foreach (['PAM_NATIVE_PHP', 'PAM_PHP'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return Tools::commandExists('pam') ? 'pam' : 'php';
    }

    /**
     * PAM runs package executables with `PHP_INI_SCAN_DIR=""`; the host PHP
     * gets its own configuration back.
     *
     * @return array<string, null>|null
     */
    public static function environment(): ?array
    {
        return getenv('PHP_INI_SCAN_DIR') === '' ? ['PHP_INI_SCAN_DIR' => null] : null;
    }
}
