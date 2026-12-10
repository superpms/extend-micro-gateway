<?php

use pms\extend\microGateway\command\MicroAppSyncCommand;
use pms\extend\microGateway\Setup;
use pms\hook\LifecycleHook;
use pms\hook\TerminalCommandHook;

if (class_exists('\pms\hook\LifecycleHook')) {
    LifecycleHook::mount(LIFECYCLE_BOOT, Setup::class);
}

if (class_exists('\pms\hook\TerminalCommandHook')) {
    TerminalCommandHook::mount(MicroAppSyncCommand::class);
}
