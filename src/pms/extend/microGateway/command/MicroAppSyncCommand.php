<?php

namespace pms\extend\microGateway\command;

use pms\annotate\Inject;
use pms\app\TerminalCommandApp;
use pms\extend\microGateway\MicroAppSync;
use pms\inject\TerminalOutputInject;

/** 同步全部登记微服务的声明、资源文件并生成调用接口。 */
class MicroAppSyncCommand extends TerminalCommandApp
{
    protected string $name = 'micro-app:sync';
    protected string $description = '同步微服务声明和调用接口';
    protected array $validate = [];

    #[Inject(TerminalOutputInject::class)]
    protected TerminalOutputInject $output;

    public function entry(): void
    {
        foreach (MicroAppSync::all() as $name => $files) {
            $this->output->writeLn($name . ' 已同步 ' . count($files) . ' 个文件');
        }
    }
}
