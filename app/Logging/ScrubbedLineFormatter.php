<?php

namespace App\Logging;

use App\Mcp\Secrets;
use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

/**
 * The log file's line format with the secrets masked: messages and exceptions quote failed requests, whose address can
 * hold a key or the bot's token (every Telegram method is called at an address with it).
 */
class ScrubbedLineFormatter extends LineFormatter
{
    public function format(LogRecord $record): string
    {
        $line = parent::format($record);
        $scrubbed = (string) Secrets::scrub($line);

        // A line that could not be checked is still a line of its own, with its time and level.
        return $scrubbed === Secrets::UNCHECKED
            ? parent::format($record->with(message: Secrets::UNCHECKED, context: []))
            : $scrubbed;
    }
}
