<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Processor\ProcessIdProcessor;

class AddProcessId
{
    public function __invoke(Logger $logger): void
    {
        $formatter = new ScrubbedLineFormatter(
            "[%datetime%] [%extra.process_id%] %channel%.%level_name%: %message% %context%\n",
            null,
            true,
            true,
        );

        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(new ProcessIdProcessor());
            $handler->setFormatter($formatter);
        }
    }
}
