<?php

declare(strict_types=1);

use Pam\Native\Internal\TemplateCompiler;
use Pam\Native\Internal\TemplateRenderer;
use Pam\Native\Internal\TreeEncoder;
use Pam\Native\PropKey;
use Pam\Native\ProtocolMismatchException;
use Pam\Native\RendererContract;
use Pam\Native\UI\Input;
use Pam\Native\UI\Text;
use Pam\Native\UI\View;

$assert ??= static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// sensitive(): extension property 1042, on any element.
$assert(PropKey::Sensitive->value === 1042, 'sensitive uses extension property 1042.');
$balance = Text::make('R$ 1.234,56')->sensitive()->properties();
$card = View::make(Text::make('4111 …'))->sensitive()->properties();
$number = Input::make()->sensitive()->properties();
$assert(
    $balance[1042] === true && $card[1042] === true && $number[1042] === true,
    'sensitive() marks texts, containers and inputs.',
);
$plain = Text::make('Hello')->properties();
$off = Text::make('Hello')->sensitive()->sensitive(false)->properties();
$password = Input::make()->secure()->properties();
$assert(
    !isset($plain[1042]) && !isset($off[1042]) && !isset($password[1042]),
    'Without sensitive() (or with sensitive(false)) nothing is sent; a password field gets it from the host, not from PHP.',
);

$template = TemplateRenderer::render(
    TemplateCompiler::compile('<Text sensitive="true">R$ 10</Text>', 'sensitive.pam.php'),
    new class {},
    [],
);
$assert($template->properties()[1042] === true, 'Templates expose the sensitive attribute.');

try {
    RendererContract::use(RendererContract::fromJson('{"abi":1,"events":[80,1002],"properties":[543,1041],"protocol":[1,1]}'));
    $encoded = (new TreeEncoder())->encode(Text::make('Hello'));
    $assert(is_string($encoded['frame']), 'A renderer without 1042 still renders elements that do not use sensitive().');
    $refused = false;
    try {
        (new TreeEncoder())->encode(Text::make('R$ 10')->sensitive());
    } catch (ProtocolMismatchException $error) {
        $refused = str_contains($error->getMessage(), 'Sensitive (1042)');
    }
    $assert($refused, 'A renderer declaring up to 1041 refuses sensitive() by name.');
    RendererContract::use(RendererContract::fromJson('{"abi":1,"events":[80,1002],"properties":[543,1042],"protocol":[1,1]}'));
    $frame = (new TreeEncoder())->encode(Text::make('R$ 10')->sensitive())['frame'];
    $assert(is_string($frame) && str_contains($frame, pack('v', 1042)), 'A renderer declaring 1042 receives it.');
} finally {
    RendererContract::use(null);
}
