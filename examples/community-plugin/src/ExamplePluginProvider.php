<?php

declare(strict_types=1);

namespace PamCommunity\Example;

use Pam\Native\Plugin\PluginProvider;
use Pam\Native\TemplateRegistry;
use Pam\Native\UI\CustomView;

final class ExamplePluginProvider implements PluginProvider
{
    public function register(): void
    {
        TemplateRegistry::component(
            'CommunityBadge',
            static function (array $props, array $_children, ?object $_scope): CustomView {
                // Name the props the native view reads: the renderer also hands
                // every component internal props (node path, styles, slots),
                // which are not view properties.
                $values = [];
                $label = $props['label'] ?? null;
                if (is_string($label) || is_int($label) || is_float($label)) {
                    $values['label'] = (string) $label;
                }
                $enabled = $props['enabled'] ?? null;
                if (is_bool($enabled)) {
                    $values['enabled'] = $enabled;
                } elseif ($enabled === 'true' || $enabled === 'false') {
                    $values['enabled'] = $enabled === 'true';
                }

                return CustomView::make('community.badge', $values);
            },
        );
    }

    public function boot(): void
    {
        // Start plugin services here after every provider has registered.
    }
}
