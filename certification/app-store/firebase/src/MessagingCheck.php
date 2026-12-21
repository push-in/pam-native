<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\Modules\NativeModules;
use Pam\Native\Style;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;

use function Pam\Native\onMounted;

/**
 * Asks the firebase plugin for the FCM token once, at launch, and writes the
 * outcome where scripts/app-store-firebase-check.sh reads it:
 * `firebase-messaging-check.txt` in PAM_NATIVE_STATE_DIR, as `ok <token>` or
 * `error <message>`. The module is called directly because
 * Firebase::messagingToken() reports a failure as null, without its message.
 */
final class MessagingCheck extends Component
{
    public const string FILE = 'firebase-messaging-check.txt';

    public function setup(): void
    {
        onMounted($this->askForTheToken(...));
    }

    private function askForTheToken(): void
    {
        NativeModules::call('firebase', 'messagingToken', [], static function (NativeModuleResult $result): void {
            $token = $result->values()['token'] ?? null;
            $outcome = $result->succeeded()
                ? 'ok '.(is_string($token) ? $token : '')
                : 'error '.$result->message();
            $directory = getenv('PAM_NATIVE_STATE_DIR');
            if (is_string($directory) && $directory !== '') {
                file_put_contents($directory.'/'.self::FILE, $outcome."\n");
            }
        });
    }

    public function render(): Element
    {
        return Screen::make(
            SafeAreaView::make(
                Text::make('App Store audit: Firebase Messaging check')->style(new Style(textColor: 0xFFF8FAFC, fontSize: 17)),
            )->style(new Style(flexGrow: 1, padding: 24)),
        )->style(new Style(flexGrow: 1, backgroundColor: 0xFF0F172A));
    }
}
