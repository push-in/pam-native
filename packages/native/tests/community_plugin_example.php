<?php

declare(strict_types=1);

use Pam\Native\Element;
use Pam\Native\Internal\BinaryValue;
use Pam\Native\Internal\TemplateCompiler;
use Pam\Native\Internal\TemplateRenderer;
use Pam\Native\Internal\Wire;
use Pam\Native\NodeKind;
use Pam\Native\PropKey;
use Pam\Native\TemplateRegistry;
use PamCommunity\Example\ExamplePluginProvider as CommunityExamplePluginProvider;

// examples/community-plugin is the package plugin authors copy: its template
// component must render inside a real template, where the renderer also hands
// internal props (node path, styles, slots) to every component factory.
/** @var Closure(bool, string): void $assert */

require_once dirname(__DIR__, 3).'/examples/community-plugin/src/ExamplePluginProvider.php';

TemplateRegistry::reset();
(new CommunityExamplePluginProvider())->register();

$findCommunityBadge = static function (Element $element) use (&$findCommunityBadge): ?Element {
    if ($element->kind === NodeKind::CustomView) {
        return $element;
    }
    foreach ($element->children() as $child) {
        if (($found = $findCommunityBadge($child)) !== null) {
            return $found;
        }
    }

    return null;
};
$communityBadgeProperties = static function (string $template, array $scope = []) use ($findCommunityBadge): string {
    $badge = $findCommunityBadge(TemplateRenderer::render(TemplateCompiler::compile($template), null, $scope));
    $properties = $badge?->properties()[PropKey::HostProperties->value] ?? null;

    return $properties instanceof BinaryValue ? $properties->bytes : '';
};

$assert(
    $communityBadgeProperties('<Column class="p-4"><CommunityBadge label="Plugin ready" enabled="false" /></Column>')
        === Wire::map(['enabled' => false, 'label' => 'Plugin ready']),
    'The community plugin example must send only label and enabled to community.badge.',
);
$assert(
    $communityBadgeProperties('<Column><CommunityBadge /></Column>') === Wire::map([]),
    'The community plugin example must leave unset props to the native defaults.',
);
$assert(
    $communityBadgeProperties('<Column><CommunityBadge :label="$name" /></Column>', ['name' => 'Ada'])
        === Wire::map(['label' => 'Ada']),
    'The community plugin example must accept a bound label.',
);

TemplateRegistry::reset();
