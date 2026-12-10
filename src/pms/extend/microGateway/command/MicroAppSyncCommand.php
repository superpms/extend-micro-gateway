<?php

namespace pms\extend\microGateway\command;

use pms\annotate\Inject;
use pms\app\TerminalCommandApp;
use pms\extend\microGateway\MicroAppSync;
use pms\inject\TerminalOutputInject;

/** 同步全部登记微服务的声明与声明文件到宿主本地目录。 */
class MicroAppSyncCommand extends TerminalCommandApp
{
    protected string $name = 'micro-app:sync';
    protected string $description = '同步微服务声明';
    protected array $validate = [];

    #[Inject(TerminalOutputInject::class)]
    protected TerminalOutputInject $output;

    public function entry(): void
    {
        foreach (MicroAppSync::all() as $name => $files) {
            $this->output->writeLn($name . ' 已同步 ' . count($files) . ' 个声明文件');
        }
    }
}
