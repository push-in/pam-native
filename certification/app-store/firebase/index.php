<?php

declare(strict_types=1);

use App\MessagingCheck;
use Pam\Native\App;

require __DIR__.'/vendor/autoload.php';

App::components(__DIR__.'/src', __DIR__.'/.pam-native/components');
App::run(new MessagingCheck());
