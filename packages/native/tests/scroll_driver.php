<?php

declare(strict_types=1);

use Pam\Native\Animation\ScrollAxis;
use Pam\Native\Animation\ScrollDriver;
use Pam\Native\Internal\TemplateCompiler;
use Pam\Native\Internal\TemplateRenderer;
use Pam\Native\Internal\TreeEncoder;
use Pam\Native\PropKey;
use Pam\Native\RendererContract;
use Pam\Native\UI\Scroll;
use Pam\Native\UI\Text;
use Pam\Native\UI\View;
use Pam\Native\Worklets\Worklet;
use Pam\Native\Worklets\WorkletTarget;

$assert ??= static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$throws = static function (Closure $body, string $message) use ($assert): void {
    try {
        $body();
    } catch (InvalidArgumentException) {
        $assert(true, $message);

        return;
    }
    $assert(false, $message);
};

// scrollDriven(): extension property 1043, wire value `<ref>|<axis>` + `<target>|<base64 PNW1>` lines.
$assert(PropKey::ScrollDriver->value === 1043, 'scrollDriven uses extension property 1043.');
$fade = Worklet::input()->interpolate(0, 120, 1, 0)->clamp(0, 1);
$lift = Worklet::input()->interpolate(0, 120, 0, -40)->clamp(-40, 0);
$driver = ScrollDriver::of('feed')
    ->drive(WorkletTarget::Opacity, $fade)
    ->drive(WorkletTarget::TranslationY, $lift);
$assert(
    $driver->encode() === "feed|y\n1|".base64_encode($fade->bytecode())."\n3|".base64_encode($lift->bytecode()),
    'The driver encodes the source, the axis and one base64 PNW1 program per target.',
);
$assert(
    (string) ScrollDriver::of('pager', ScrollAxis::Horizontal)->drive(WorkletTarget::RotationDegrees, Worklet::input())
        === "pager|x\n5|".base64_encode(Worklet::input()->bytecode()),
    'Horizontal drivers read the x offset.',
);
$assert($driver->source === 'feed' && $driver->axis === ScrollAxis::Vertical, 'The source and axis stay readable.');
$all = ScrollDriver::of('feed');
foreach (WorkletTarget::cases() as $target) {
    $all = $all->drive($target, Worklet::input());
}
$assert(count(explode("\n", $all->encode())) === 6, 'Every worklet target can be driven at once.');

$throws(static fn () => ScrollDriver::of('feed')->encode(), 'A driver without tracks is refused.');
$throws(
    static fn () => ScrollDriver::of('feed')->drive(WorkletTarget::Scale, $fade)->drive(WorkletTarget::Scale, $lift),
    'A target can be driven once.',
);
foreach (['', 'has space', 'a|b', "a\nb", str_repeat('r', 65)] as $ref) {
    $throws(static fn () => ScrollDriver::of($ref), 'Sources follow the nativeRef rules: '.json_encode($ref));
}

try {
    RendererContract::use(RendererContract::fromJson('{"abi":1,"events":[80,1002],"properties":[543,1043],"protocol":[1,1]}'));
    $header = View::make(Text::make('Title'))->scrollDriven($driver);
    $assert(
        $header->properties()[1043] === $driver->encode(),
        'A renderer declaring 1043 gets the driver on any element.',
    );
    $frame = (new TreeEncoder())->encode(View::make($header, Scroll::make(Text::make('Rows'))->nativeRef('feed')))['frame'];
    $assert(is_string($frame) && str_contains($frame, pack('v', 1043)) && str_contains($frame, 'feed|y'), 'The driver reaches the wire.');

    $scope = new class ($driver) {
        public function __construct(public ScrollDriver $driver) {}
    };
    $template = TemplateRenderer::render(
        TemplateCompiler::compile('<View :scrollDriven="$driver"><Text>Title</Text></View>', 'scroll-driver.pam.php'),
        $scope,
        [],
    );
    $assert($template->properties()[1043] === $driver->encode(), 'Templates take a typed driver.');

    // Before 1043 (a host without scroll drivers) the view stays static: no
    // property, and no protocol error for the whole tree.
    RendererContract::use(RendererContract::fromJson('{"abi":1,"events":[80,1002],"properties":[543,1042],"protocol":[1,1]}'));
    $static = View::make(Text::make('Title'))->scrollDriven($driver);
    $assert(!isset($static->properties()[1043]), 'An older renderer gets no driver.');
    $assert(is_string((new TreeEncoder())->encode($static)['frame']), 'An older renderer still renders the driven view.');
    $staticTemplate = TemplateRenderer::render(
        TemplateCompiler::compile('<View :scrollDriven="$driver"><Text>Title</Text></View>', 'scroll-driver-old.pam.php'),
        $scope,
        [],
    );
    $assert(!isset($staticTemplate->properties()[1043]), 'Templates drop the driver for an older renderer too.');
} finally {
    RendererContract::use(null);
}
