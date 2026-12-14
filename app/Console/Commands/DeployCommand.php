<?php

namespace App\Console\Commands;

use App\Mcp\McpNotifier;
use App\Services\Deploy\Deployer;
use Illuminate\Console\Command;
use Throwable;

class DeployCommand extends Command
{
    protected $signature = 'deploy
        {--status : Show the deployed commit, the branch\'s latest commit and what a deploy would do; change nothing}
        {--dry-run : Same check as a deploy, without changing anything}
        {--migrate : Also run `migrate --force` after the update}
        {--run= : Run id given by the MCP deploy tool: sends the Telegram note when done}';

    protected $description = 'Pull the deploy branch from the public GitHub repository into this checkout, then composer install (when the lock changed) and config:cache';

    public function handle(Deployer $deployer): int
    {
        if ($this->option('status')) {
            $this->line(json_encode($deployer->plan() + ['last' => $deployer->last()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return 0;
        }

        $summary = $deployer->deploy((bool) $this->option('dry-run'), (bool) $this->option('migrate'), fn (string $line) => $this->line($line));

        if ($run = $this->option('run')) {
            $line = "{$summary['result']}: " . ($summary['deployed'] ?? '?') . ' -> ' . ($summary['latest'] ?? '?');
            if (!empty($summary['failed_step'])) {
                $line .= " (failed at {$summary['failed_step']})";
            }
            try {
                app(McpNotifier::class)->applied('deploy', $run, [$line, ...array_slice($summary['blocked'] ?? [], 0, 10)]);
            } catch (Throwable $e) {
                // The deploy replaced the code under this running command; the note's classes load only now.
                $this->line('Telegram note not sent: ' . $e->getMessage());
            }
        }

        return in_array($summary['result'], ['deployed', 'up_to_date', 'dry_run'], true) ? 0 : 1;
    }
}
