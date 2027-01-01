<?php

namespace App\Services\Deploy;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Updates the server's checkout to the deploy branch of the public GitHub repository: fetch, fast-forward, then
 * `composer install --no-dev` when composer.json/composer.lock changed, optional migrations, and config:cache.
 *
 * It touches only files git tracks. Untracked and ignored files (.env, storage/, vendor/, bootstrap/cache) are never
 * read or written, except an untracked file at a path the update adds, which must already hold the same content.
 * A tracked file that differs from the commit on the server (an IDE upload, a hand edit) blocks the deploy, unless
 * it already holds exactly what the branch has: then the update leaves it as it is.
 *
 * The steps after the update are noted in pending.json before the code moves and struck off as they finish, so a deploy
 * that failed or was killed half-way is finished by the next one, also when no new commit has come.
 */
class Deployer
{
    public const MATCHES = 'matches_branch';
    public const DIFFERS = 'differs_from_branch';
    public const UNTRACKED_DIFFERS = 'untracked_file_in_the_way';

    private string $root;
    private string $stateDir;
    /** @var callable(string): void */
    private $out;

    public function __construct(?string $root = null, ?string $stateDir = null)
    {
        $this->root = rtrim($root ?? base_path(), '/');
        $this->stateDir = rtrim($stateDir ?? storage_path('app/deploy'), '/');
        $this->out = fn (string $line) => null;
    }

    public function stateDir(): string
    {
        return $this->stateDir;
    }

    public function isCheckout(): bool
    {
        return is_dir("$this->root/.git");
    }

    /** The last deploy's summary, as `deploy()` saved it. */
    public function last(): ?array
    {
        $json = @file_get_contents("$this->stateDir/last.json");

        return $json === false ? null : json_decode($json, true);
    }

    /**
     * The steps an earlier deploy left undone: composer_install, migrate (it was asked to), new_migrations; null when
     * the last one finished. config:cache is always among them.
     */
    private function pending(): ?array
    {
        $json = @file_get_contents("$this->stateDir/pending.json");
        $pending = $json === false ? null : json_decode($json, true);

        return is_array($pending) ? $pending + ['composer_install' => false, 'migrate' => false, 'new_migrations' => []] : null;
    }

    private function savePending(?array $pending): void
    {
        $file = "$this->stateDir/pending.json";
        if ($pending === null) {
            @unlink($file);
        } elseif (@file_put_contents("$file.tmp", json_encode($pending)) === false || !@rename("$file.tmp", $file)) {
            throw new RuntimeException("cannot write $file");
        }
    }

    /** @return string[] the names of the steps in pending() */
    private function steps(?array $pending): array
    {
        return $pending === null ? [] : array_values(array_filter([
            $pending['composer_install'] ? 'composer install' : null,
            $pending['migrate'] ? 'migrate' : null,
            'config:cache',
        ]));
    }

    /** True while a deploy holds the lock. */
    public function isRunning(): bool
    {
        $lock = $this->lock();
        if ($lock === null) {
            return true;
        }
        flock($lock, LOCK_UN);
        fclose($lock);

        return false;
    }

    /**
     * Fetches the branch and says what a deploy would do: the commit on the server, the branch's commit, the commits
     * and files between them, local changes to tracked files, what blocks the deploy, and the steps an earlier deploy
     * left undone (unfinished), which the next one runs.
     */
    public function plan(): array
    {
        $branch = config('deploy.branch');
        if (!$this->isCheckout()) {
            return ['ok' => false, 'blocked' => ["$this->root is not a git checkout: see the one-time setup in the deploy PR"]];
        }
        $this->git(['fetch', '--quiet', '--no-tags', config('deploy.repo'), "+refs/heads/$branch:refs/remotes/origin/$branch"], 120);
        $head = $this->git(['rev-parse', 'HEAD']);
        $target = $this->git(['rev-parse', "refs/remotes/origin/$branch"]);

        $pending = $this->pending();
        $plan = [
            'ok' => true,
            'branch' => $branch,
            'deployed' => $this->commit($head),
            'latest' => $this->commit($target),
            'deployed_sha' => $head,
            'latest_sha' => $target,
            'up_to_date' => $head === $target,
            'commits' => [],
            'files' => [],
            'local_changes' => [],
            'blocked' => [],
            'unfinished' => $this->steps($pending),
            'composer_install' => $pending['composer_install'] ?? false,
            'new_migrations' => $pending['new_migrations'] ?? [],
        ];

        $isAncestor = $head === $target || $this->gitStatus(['merge-base', '--is-ancestor', $head, $target]) === 0;
        if (!$isAncestor) {
            $own = $this->lines($this->git(['log', '--format=%h %s', '-n', '20', "$target..$head"]));
            $plan['blocked'][] = "The server's commit is not in $branch (it has commits $branch doesn't, or $branch was rewritten): " . implode('; ', $own);
        }

        if (!$plan['up_to_date'] && $isAncestor) {
            $plan['commits'] = $this->lines($this->git(['log', '--format=%h %s', '-n', '50', "$head..$target"]));
            foreach ($this->nameStatus($head, $target) as [$status, $path]) {
                $plan['files'][] = "$status $path";
                if (in_array($path, ['composer.json', 'composer.lock'], true)) {
                    $plan['composer_install'] = true;
                }
                $migration = basename($path, '.php');
                if ($status === 'A' && str_starts_with($path, 'database/migrations/') && !in_array($migration, $plan['new_migrations'], true)) {
                    $plan['new_migrations'][] = $migration;
                }
            }
        }

        $plan['local_changes'] = $this->localChanges($head, $target);
        array_push($plan['blocked'], ...$this->blockers($plan['local_changes'], $branch));
        if ($plan['up_to_date']) {
            // Nothing to deploy: local edits are reported, they block nothing.
            $plan['blocked'] = [];
        }
        $plan['ok'] = $plan['blocked'] === [];

        return $plan;
    }

    /**
     * Runs the deploy. Returns its summary (also saved as last.json): result is up_to_date, dry_run, refused,
     * deployed or failed.
     *
     * @param callable(string): void|null $out gets each line as it happens
     */
    public function deploy(bool $dryRun = false, bool $migrate = false, ?callable $out = null): array
    {
        $this->out = $out ?? fn (string $line) => null;
        @mkdir($this->stateDir, 0775, true);
        $lock = $this->lock();
        if ($lock === null) {
            $this->say('Another deploy is running.');

            return ['result' => 'refused', 'reason' => 'another deploy is running'];
        }

        $summary = ['started_at' => now()->toIso8601String(), 'dry_run' => $dryRun];
        try {
            $plan = $this->plan();
            $summary += array_intersect_key($plan, array_flip(['deployed', 'latest', 'commits', 'files', 'local_changes', 'blocked', 'unfinished', 'composer_install', 'new_migrations']));

            if (!empty($plan['blocked'])) {
                $this->say('Deploy refused:');
                array_map(fn ($b) => $this->say("- $b"), $plan['blocked']);

                return $this->finish($summary + ['result' => 'refused']);
            }
            $before = $this->pending();
            $later = !$migrate && ($before['migrate'] ?? false) ? array_diff($plan['new_migrations'], $before['new_migrations']) : [];
            if ($later) {
                // migrate runs everything there is, and nobody has asked for these yet.
                $this->say('Deploy refused: an earlier deploy was asked to migrate and did not finish, and there are later migrations now: '
                    . implode(', ', $later) . '. Deploy with migrate to run them all.');

                return $this->finish($summary + ['result' => 'refused', 'reason' => 'later migrations need migrate: ' . implode(', ', $later)]);
            }
            if ($plan['up_to_date'] && !$plan['unfinished']) {
                $this->say("Up to date at {$plan['deployed']}.");

                return $this->finish($summary + ['result' => 'up_to_date']);
            }
            if ($plan['unfinished']) {
                $this->say('An earlier deploy did not finish, still to run: ' . implode(', ', $plan['unfinished']) . '.');
            }
            if ($plan['up_to_date']) {
                $this->say("The code is up to date at {$plan['deployed']}.");
            } else {
                $this->say("{$plan['deployed']} -> {$plan['latest']}, " . count($plan['commits']) . ' commit(s):');
                array_map(fn ($c) => $this->say("  $c"), $plan['commits']);
                foreach ($plan['local_changes'] as $path => $state) {
                    $this->say("  $path is already as on {$plan['branch']} on the server");
                }
            }
            if ($dryRun) {
                $this->say('Dry run: nothing changed.' . ($plan['composer_install'] ? ' Would run composer install.' : '')
                    . ($plan['new_migrations'] ? ' New migrations: ' . implode(', ', $plan['new_migrations']) . '.' : ''));

                return $this->finish($summary + ['result' => 'dry_run']);
            }

            // The commits the plan was made for, not the branch as it is now: a status call fetches too, and a commit
            // it brings in meanwhile was not checked (composer.lock, local changes).
            $head = $plan['deployed_sha'];
            $target = $plan['latest_sha'];
            // Loads the logger before the code under this process changes.
            Log::info("deploy: updating {$plan['deployed']} -> {$plan['latest']}");
            $migrate = $migrate || ($before['migrate'] ?? false);
            $pending = ['composer_install' => $plan['composer_install'], 'migrate' => $migrate, 'new_migrations' => $plan['new_migrations']];
            $step = 'git';
            if (!$plan['up_to_date'] && $plan['local_changes'] !== []) {
                // Every local change already holds the branch's content (checked again right now), so a hard
                // reset to the branch changes no file's content. Untracked files outside the update stay.
                $now = $this->localChanges($head, $target);
                if ($this->git(['rev-parse', 'HEAD']) !== $head || in_array(self::DIFFERS, $now, true) || in_array(self::UNTRACKED_DIFFERS, $now, true)) {
                    $blocked = $this->blockers($now, $plan['branch']) ?: ['the checkout moved to another commit'];
                    $this->say('Deploy refused: files on the server changed during the deploy.');
                    array_map(fn ($b) => $this->say("- $b"), $blocked);

                    return $this->finish(['result' => 'refused', 'local_changes' => $now, 'blocked' => $blocked] + $summary);
                }
            }
            $this->savePending($pending);
            if (!$plan['up_to_date']) {
                try {
                    // Without local changes git itself refuses if anything changed since the plan.
                    $this->git($plan['local_changes'] === [] ? ['merge', '--ff-only', '--quiet', $target] : ['reset', '--hard', '--quiet', $target]);
                } catch (RuntimeException $e) {
                    $this->savePending($before);
                    throw $e;
                }
                $this->say('Code updated to ' . $this->commit($this->git(['rev-parse', 'HEAD'])) . '.');
            }

            $migrated = false;
            try {
                if ($plan['composer_install']) {
                    $step = 'composer install';
                    $this->say('composer install --no-dev ...');
                    $this->run([$this->php(), $this->composer(), 'install', '--no-dev', '--no-interaction', '--no-progress', '--prefer-dist', '--optimize-autoloader'], 900);
                    $this->savePending($pending = ['composer_install' => false] + $pending);
                }
                if ($migrate) {
                    $step = 'migrate';
                    $this->say('php artisan migrate --force ...');
                    $this->run([$this->php(), "$this->root/artisan", 'migrate', '--force'], 300);
                    $migrated = true;
                    $this->savePending($pending = ['migrate' => false, 'new_migrations' => []] + $pending);
                } elseif ($plan['new_migrations']) {
                    $this->say('New migrations were not run: ' . implode(', ', $plan['new_migrations']) . '.');
                }
                // Also needed after composer install: its filament:upgrade script clears the config cache.
                $step = 'config:cache';
                $this->run([$this->php(), "$this->root/artisan", 'config:cache'], 300);
                $this->savePending(null);
            } catch (RuntimeException $e) {
                $this->say("Failed at $step: " . $e->getMessage());
                if (!$plan['up_to_date']) {
                    $this->say("The code is at the new commit; the previous one was {$plan['deployed']}.");
                }
                $this->say('The next deploy runs what is left: ' . implode(', ', $this->steps($pending)) . '.');

                return $this->finish(['result' => 'failed', 'failed_step' => $step, 'migrated' => $migrated, 'unfinished' => $this->steps($pending)] + $summary);
            }
            $this->say('Deployed. Queue workers take the new code within about a minute.');

            return $this->finish(['result' => 'deployed', 'migrated' => $migrated, 'unfinished' => []] + $summary);
        } catch (RuntimeException $e) {
            $this->say('Failed: ' . $e->getMessage());

            return $this->finish($summary + ['result' => 'failed', 'failed_step' => $step ?? 'plan']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Tracked files that differ from HEAD on disk, and untracked files at paths the update adds, each with whether it
     * already holds the target commit's content.
     *
     * @return array<string, string> path => self::MATCHES | self::DIFFERS | self::UNTRACKED_DIFFERS
     */
    private function localChanges(string $head, string $target): array
    {
        $changes = [];
        // Not trimmed: each entry starts with a two-letter status that may begin with a space.
        $status = $this->run([config('deploy.git'), 'status', '--porcelain=v1', '-z', '--no-renames', '--untracked-files=no', '--ignore-submodules'], 60, false);
        foreach (array_filter(explode("\0", $status), 'strlen') as $entry) {
            $path = substr($entry, 3);
            $changes[$path] = $this->blob($target, $path) === $this->diskBlob($path) ? self::MATCHES : self::DIFFERS;
        }
        if ($head !== $target) {
            foreach ($this->nameStatus($head, $target) as [$st, $path]) {
                if ($st !== 'A') {
                    continue;
                }
                if (!isset($changes[$path]) && (file_exists("$this->root/$path") || is_link("$this->root/$path"))) {
                    $changes[$path] = $this->blob($target, $path) === $this->diskBlob($path) ? self::MATCHES : self::UNTRACKED_DIFFERS;
                }
                // An untracked file where the update needs a directory: a hard reset would delete it.
                for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
                    if (!isset($changes[$dir]) && (is_file("$this->root/$dir") || is_link("$this->root/$dir")) && $this->blob($head, $dir) === null) {
                        $changes[$dir] = self::UNTRACKED_DIFFERS;
                    }
                }
            }
        }
        ksort($changes);

        return $changes;
    }

    /** @return string[] why these local changes block a deploy */
    private function blockers(array $changes, string $branch): array
    {
        $blocked = [];
        foreach ($changes as $path => $state) {
            if ($state === self::DIFFERS) {
                $blocked[] = "$path was changed on the server and differs from $branch";
            } elseif ($state === self::UNTRACKED_DIFFERS) {
                $blocked[] = "$path is an untracked file on the server in the way of what $branch adds";
            }
        }

        return $blocked;
    }

    /** @return list<array{0: string, 1: string}> [status letter, path] */
    private function nameStatus(string $from, string $to): array
    {
        $parts = array_values(array_filter(explode("\0", $this->git(['diff', '--name-status', '--no-renames', '-z', $from, $to])), 'strlen'));
        $pairs = [];
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $pairs[] = [$parts[$i][0], $parts[$i + 1]];
        }

        return $pairs;
    }

    private function blob(string $commit, string $path): ?string
    {
        $p = $this->process([config('deploy.git'), 'rev-parse', '-q', '--verify', "$commit:$path"]);
        $p->run();

        return $p->isSuccessful() ? trim($p->getOutput()) : null;
    }

    /** The blob id git would give the file on disk, or null when it is missing. */
    private function diskBlob(string $path): ?string
    {
        $full = "$this->root/$path";
        if (is_link($full)) {
            $p = $this->process([config('deploy.git'), 'hash-object', '--stdin']);
            $p->setInput((string) readlink($full));
            $p->run();

            return $p->isSuccessful() ? trim($p->getOutput()) : null;
        }
        if (!is_file($full)) {
            return null;
        }

        return $this->git(['hash-object', '--', $path]);
    }

    private function commit(string $sha): string
    {
        return $this->git(['log', '-1', '--format=%h %s', $sha]);
    }

    private function git(array $args, int $timeout = 60): string
    {
        return trim($this->run([config('deploy.git'), ...$args], $timeout, false));
    }

    private function gitStatus(array $args): int
    {
        $p = $this->process([config('deploy.git'), ...$args]);
        $p->run();

        return (int) $p->getExitCode();
    }

    /** Runs a command in the checkout; throws with its output when it fails. */
    private function run(array $cmd, int $timeout, bool $echo = true): string
    {
        $p = $this->process($cmd, $timeout);
        $p->run($echo ? function ($type, $buffer) {
            foreach ($this->lines($buffer) as $line) {
                $this->say("  $line");
            }
        } : null);
        if (!$p->isSuccessful()) {
            $tail = mb_substr(trim($p->getErrorOutput() ?: $p->getOutput()), -2000);
            throw new RuntimeException(basename($cmd[0]) . ' ' . ($cmd[1] ?? '') . " exited with {$p->getExitCode()}: $tail");
        }

        return $p->getOutput();
    }

    private function process(array $cmd, int $timeout = 60): Process
    {
        $env = [
            'GIT_TERMINAL_PROMPT' => '0',
            'COMPOSER_NO_INTERACTION' => '1',
            // A fetch or a merge must not start git's background gc: on shared hosting it can be killed half-way.
            'GIT_CONFIG_COUNT' => '2',
            'GIT_CONFIG_KEY_0' => 'gc.auto',
            'GIT_CONFIG_VALUE_0' => '0',
            'GIT_CONFIG_KEY_1' => 'maintenance.auto',
            'GIT_CONFIG_VALUE_1' => 'false',
        ];
        if (!getenv('HOME')) {
            $env['HOME'] = $this->home();
        }

        return new Process($cmd, $this->root, $env, null, $timeout);
    }

    private function php(): string
    {
        // A web request's PHP_BINARY is the server's PHP; the CLI binary sits next to it.
        return PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
    }

    private function composer(): string
    {
        return config('deploy.composer') ?: $this->home() . '/bin/composer.phar';
    }

    private function home(): string
    {
        return getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
    }

    /** @return resource|null the held lock, or null when another deploy holds it */
    private function lock()
    {
        @mkdir($this->stateDir, 0775, true);
        $lock = fopen("$this->stateDir/deploy.lock", 'c');
        if ($lock === false) {
            throw new RuntimeException("cannot open $this->stateDir/deploy.lock");
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return null;
        }

        return $lock;
    }

    private function say(string $line): void
    {
        ($this->out)($line);
        @file_put_contents("$this->stateDir/deploy.log", '[' . now()->toDateTimeString() . "] $line\n", FILE_APPEND);
    }

    private function finish(array $summary): array
    {
        $summary['finished_at'] = now()->toIso8601String();
        if (!$summary['dry_run']) {
            @file_put_contents("$this->stateDir/last.json", json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        }
        Log::info('deploy: ' . json_encode(array_diff_key($summary, ['files' => 1, 'commits' => 1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $summary;
    }

    private function lines(string $text): array
    {
        return array_values(array_filter(array_map('rtrim', explode("\n", $text)), 'strlen'));
    }
}
