<?php

namespace Tests\Unit\Services\Deploy;

use App\Mcp\McpNotifier;
use App\Mcp\Servers\BigCatsServer;
use App\Mcp\Tools\DeployTool;
use App\Services\Deploy\Deployer;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real git in a temp dir: origin.git (stands in for GitHub), dev (where commits are made and pushed) and server (the
 * checkout that is deployed). The repo's own `artisan` and a fake composer.phar write their arguments to *.calls files.
 */
class DeployerTest extends TestCase
{
    private string $tmp;
    private string $server;
    private string $dev;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/deploy-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        $this->dev = "$this->tmp/dev";
        $this->server = "$this->tmp/server";

        $this->sh(['git', 'init', '-q', '--bare', '-b', 'master', "$this->tmp/origin.git"], $this->tmp);
        $this->sh(['git', 'init', '-q', '-b', 'master', $this->dev], $this->tmp);
        $this->write('artisan', "<?php file_put_contents(__DIR__ . '/artisan.calls', implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n");
        $this->write('.gitignore', "/.env\n/storage/\n/vendor/\n*.calls\n");
        $this->write('app.php', "v1\n");
        $this->write('composer.lock', "{}\n");
        $this->commit('initial');
        $this->sh(['git', 'remote', 'add', 'origin', "$this->tmp/origin.git"], $this->dev);
        $this->sh(['git', 'push', '-q', 'origin', 'master'], $this->dev);
        $this->sh(['git', 'clone', '-q', "$this->tmp/origin.git", $this->server], $this->tmp);

        // Server-only files that must survive every deploy.
        file_put_contents("$this->server/.env", "SECRET=1\n");
        mkdir("$this->server/storage");
        file_put_contents("$this->server/storage/data.txt", "keep\n");
        file_put_contents("$this->server/notes.txt", "untracked, not in the update\n");

        file_put_contents("$this->tmp/composer.phar", "<?php file_put_contents(getcwd() . '/composer.calls', implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n");
        config(['deploy.repo' => "$this->tmp/origin.git", 'deploy.branch' => 'master', 'deploy.git' => 'git', 'deploy.composer' => "$this->tmp/composer.phar"]);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->tmp]))->run();
        Mockery::close();
        parent::tearDown();
    }

    private function deployer(): Deployer
    {
        return new Deployer($this->server, "$this->tmp/state");
    }

    public function test_fast_forward_keeps_server_files_and_caches_config(): void
    {
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $summary = $this->deployer()->deploy();

        $this->assertSame('deployed', $summary['result']);
        $this->assertSame($this->headOf($this->dev), $this->headOf($this->server));
        $this->assertSame("v2\n", file_get_contents("$this->server/app.php"));
        $this->assertSame("SECRET=1\n", file_get_contents("$this->server/.env"));
        $this->assertSame("keep\n", file_get_contents("$this->server/storage/data.txt"));
        $this->assertFileExists("$this->server/notes.txt");
        $this->assertSame("config:cache\n", file_get_contents("$this->server/artisan.calls"));
        $this->assertFileDoesNotExist("$this->server/composer.calls");
        $this->assertStringContainsString('feat: v2', $summary['commits'][0]);
        $this->assertSame('deployed', $this->deployer()->last()['result']);
        $this->assertStringContainsString('Deployed.', file_get_contents("$this->tmp/state/deploy.log"));
    }

    public function test_composer_runs_when_the_lock_changes_then_config_cache(): void
    {
        $this->write('composer.lock', "{\"packages\":[]}\n");
        $this->write('database/migrations/2026_12_13_000000_add_x.php', "<?php\n");
        $this->commit('chore: deps');

        $summary = $this->deployer()->deploy();

        $this->assertSame('deployed', $summary['result']);
        $this->assertTrue($summary['composer_install']);
        $this->assertSame(['2026_12_13_000000_add_x'], $summary['new_migrations']);
        $this->assertStringStartsWith('install --no-dev', file_get_contents("$this->server/composer.calls"));
        // Migrations only run when asked.
        $this->assertSame("config:cache\n", file_get_contents("$this->server/artisan.calls"));
    }

    public function test_migrate_when_asked(): void
    {
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $this->deployer()->deploy(false, true);

        $this->assertSame("migrate --force\nconfig:cache\n", file_get_contents("$this->server/artisan.calls"));
    }

    public function test_a_server_edit_that_differs_from_master_blocks_the_deploy(): void
    {
        file_put_contents("$this->server/app.php", "edited on the server\n");
        $before = $this->headOf($this->server);
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $summary = $this->deployer()->deploy();

        $this->assertSame('refused', $summary['result']);
        $this->assertSame(['app.php' => Deployer::DIFFERS], $summary['local_changes']);
        $this->assertSame($before, $this->headOf($this->server));
        $this->assertSame("edited on the server\n", file_get_contents("$this->server/app.php"));
        $this->assertFileDoesNotExist("$this->server/artisan.calls");
    }

    public function test_an_edit_to_a_file_the_update_does_not_touch_also_blocks(): void
    {
        file_put_contents("$this->server/composer.lock", "{\"wip\":1}\n");
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $this->assertSame('refused', $this->deployer()->deploy()['result']);
    }

    public function test_files_already_uploaded_with_masters_content_are_fine(): void
    {
        // The IDE uploaded the merged change before the deploy: a modified file and a new one, both as on master.
        $this->write('app.php', "v2\n");
        $this->write('app/New.php', "<?php // new\n");
        $this->commit('feat: v2');
        file_put_contents("$this->server/app.php", "v2\n");
        mkdir("$this->server/app");
        file_put_contents("$this->server/app/New.php", "<?php // new\n");

        $plan = $this->deployer()->plan();
        $this->assertTrue($plan['ok']);
        $this->assertSame(['app.php' => Deployer::MATCHES, 'app/New.php' => Deployer::MATCHES], $plan['local_changes']);

        $summary = $this->deployer()->deploy();

        $this->assertSame('deployed', $summary['result']);
        $this->assertSame($this->headOf($this->dev), $this->headOf($this->server));
        $this->assertSame('', $this->sh(['git', 'status', '--porcelain', '--untracked-files=no'], $this->server));
        $this->assertFileExists("$this->server/notes.txt");
        $this->assertSame("SECRET=1\n", file_get_contents("$this->server/.env"));
    }

    public function test_an_untracked_file_with_other_content_where_master_adds_one_blocks(): void
    {
        $this->write('app/New.php', "<?php // master\n");
        $this->commit('feat: new');
        mkdir("$this->server/app");
        file_put_contents("$this->server/app/New.php", "<?php // server\n");

        $summary = $this->deployer()->deploy();

        $this->assertSame('refused', $summary['result']);
        $this->assertSame(['app/New.php' => Deployer::UNTRACKED_DIFFERS], $summary['local_changes']);
        $this->assertSame("<?php // server\n", file_get_contents("$this->server/app/New.php"));
    }

    public function test_an_untracked_file_where_master_adds_a_directory_blocks(): void
    {
        // app.php is already uploaded, so the update would be a hard reset, which deletes an untracked file in the way.
        $this->write('app.php', "v2\n");
        $this->write('docs/readme.md', "# docs\n");
        $this->commit('feat: docs');
        file_put_contents("$this->server/app.php", "v2\n");
        file_put_contents("$this->server/docs", "server notes\n");

        $summary = $this->deployer()->deploy();

        $this->assertSame('refused', $summary['result']);
        $this->assertSame(['app.php' => Deployer::MATCHES, 'docs' => Deployer::UNTRACKED_DIFFERS], $summary['local_changes']);
        $this->assertSame(['docs is an untracked file on the server in the way of what master adds'], $summary['blocked']);
        $this->assertSame("server notes\n", file_get_contents("$this->server/docs"));
    }

    public function test_a_file_changed_while_the_deploy_runs_is_named_in_the_refusal(): void
    {
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');
        file_put_contents("$this->server/app.php", "v2\n");

        $summary = $this->deployer()->deploy(false, false, function (string $line) {
            if (str_contains($line, 'commit(s):')) {
                file_put_contents("$this->server/app.php", "edited after the check\n");
            }
        });

        $this->assertSame('refused', $summary['result']);
        $this->assertSame(['app.php' => Deployer::DIFFERS], $summary['local_changes']);
        $this->assertSame(['app.php was changed on the server and differs from master'], $summary['blocked']);
        $this->assertSame($summary['blocked'], $this->deployer()->last()['blocked']);
        $this->assertSame("edited after the check\n", file_get_contents("$this->server/app.php"));
    }

    public function test_migrated_tells_what_ran_when_a_later_step_fails(): void
    {
        $this->write('artisan', "<?php file_put_contents(__DIR__ . '/artisan.calls', implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\nexit((\$argv[1] ?? '') === 'config:cache' ? 1 : 0);\n");
        $this->commit('chore: config:cache fails');

        $summary = $this->deployer()->deploy(false, true);

        $this->assertSame(['failed', 'config:cache', true], [$summary['result'], $summary['failed_step'], $summary['migrated']]);
    }

    /** Makes the fake composer fail, or work again. */
    private function composerFails(bool $fails): void
    {
        $code = $fails ? 1 : 0;
        file_put_contents("$this->tmp/composer.phar", "<?php file_put_contents(getcwd() . '/composer.calls', implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\nexit($code);\n");
    }

    public function test_the_next_deploy_finishes_one_that_failed_half_way(): void
    {
        $this->write('composer.lock', "{\"packages\":[]}\n");
        $this->write('database/migrations/2026_12_13_000000_add_x.php', "<?php\n");
        $this->commit('chore: deps');
        $this->composerFails(true);

        $summary = $this->deployer()->deploy(false, true);
        $steps = ['composer install', 'migrate', 'config:cache'];
        $this->assertSame(['failed', 'composer install', $steps], [$summary['result'], $summary['failed_step'], $summary['unfinished']]);
        $this->assertSame($this->headOf($this->dev), $this->headOf($this->server));

        // Status and a dry run say so and run nothing.
        $plan = $this->deployer()->plan();
        $this->assertSame([true, true, $steps], [$plan['up_to_date'], $plan['composer_install'], $plan['unfinished']]);
        $lines = [];
        $this->assertSame('dry_run', $this->deployer()->deploy(true, false, function (string $line) use (&$lines) {
            $lines[] = $line;
        })['result']);
        $this->assertContains('An earlier deploy did not finish, still to run: composer install, migrate, config:cache.', $lines);
        $this->assertSame(1, substr_count(file_get_contents("$this->server/composer.calls"), 'install --no-dev'));

        // No new commit, and migrate isn't asked for again.
        $this->composerFails(false);
        $summary = $this->deployer()->deploy();
        $this->assertSame(['deployed', true, []], [$summary['result'], $summary['migrated'], $summary['unfinished']]);
        $this->assertSame(2, substr_count(file_get_contents("$this->server/composer.calls"), 'install --no-dev'));
        $this->assertSame("migrate --force\nconfig:cache\n", file_get_contents("$this->server/artisan.calls"));
        $this->assertFileDoesNotExist("$this->tmp/state/pending.json");

        $this->assertSame('up_to_date', $this->deployer()->deploy()['result']);
        $this->assertSame("migrate --force\nconfig:cache\n", file_get_contents("$this->server/artisan.calls"));
    }

    public function test_steps_left_undone_come_with_the_next_commit(): void
    {
        $this->write('composer.lock', "{\"packages\":[]}\n");
        $this->commit('chore: deps');
        $this->composerFails(true);
        $this->deployer()->deploy();

        // The update itself fails: what the first deploy left undone is still known.
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');
        file_put_contents("$this->server/.git/index.lock", '');
        $this->assertSame(['failed', 'git'], array_values(array_intersect_key($this->deployer()->deploy(), ['result' => 1, 'failed_step' => 1])));
        unlink("$this->server/.git/index.lock");
        $this->assertSame(['composer install', 'config:cache'], $this->deployer()->plan()['unfinished']);

        $this->composerFails(false);
        $summary = $this->deployer()->deploy();
        $this->assertSame(['deployed', true], [$summary['result'], $summary['composer_install']]);
        $this->assertSame("v2\n", file_get_contents("$this->server/app.php"));
        $this->assertSame([], $this->deployer()->plan()['unfinished']);
    }

    public function test_a_later_migration_is_not_run_without_being_asked_for(): void
    {
        $this->write('composer.lock', "{\"packages\":[]}\n");
        $this->write('database/migrations/2026_12_13_000000_add_x.php', "<?php\n");
        $this->commit('chore: deps');
        $this->composerFails(true);
        $this->deployer()->deploy(false, true);
        $this->write('database/migrations/2026_12_14_000000_drop_y.php', "<?php\n");
        $this->commit('feat: drop y');
        $this->composerFails(false);
        $head = $this->headOf($this->server);

        $summary = $this->deployer()->deploy();

        $this->assertSame(['refused', 'later migrations need migrate: 2026_12_14_000000_drop_y'], [$summary['result'], $summary['reason']]);
        $this->assertSame($head, $this->headOf($this->server));
        $this->assertFileDoesNotExist("$this->server/artisan.calls");
        $this->assertSame(['composer install', 'migrate', 'config:cache'], $this->deployer()->plan()['unfinished']);

        $summary = $this->deployer()->deploy(false, true);
        $this->assertSame(['deployed', true, []], [$summary['result'], $summary['migrated'], $summary['unfinished']]);
        $this->assertSame("migrate --force\nconfig:cache\n", file_get_contents("$this->server/artisan.calls"));
    }

    public function test_finished_steps_are_not_run_again(): void
    {
        $artisan = file_get_contents("$this->dev/artisan");
        $this->write('artisan', $artisan . "exit((\$argv[1] ?? '') === 'config:cache' ? 1 : 0);\n");
        $this->write('composer.lock', "{\"packages\":[]}\n");
        $this->commit('chore: config:cache fails');
        $this->assertSame(['config:cache'], $this->deployer()->deploy(false, true)['unfinished']);

        $this->write('artisan', $artisan);
        $this->commit('fix: config:cache');
        $this->assertSame('deployed', $this->deployer()->deploy()['result']);
        $this->assertSame(1, substr_count(file_get_contents("$this->server/composer.calls"), 'install --no-dev'));
        $this->assertSame("migrate --force\nconfig:cache\nconfig:cache\n", file_get_contents("$this->server/artisan.calls"));
    }

    public function test_git_runs_without_its_background_maintenance(): void
    {
        // A wrapper that notes what git reads from the environment the Deployer gives it.
        file_put_contents("$this->tmp/git-noted", "#!/bin/sh\necho \"$1 gc.auto=$(git config --get gc.auto) maintenance.auto=$(git config --get maintenance.auto)\" >> \"$(dirname \"$0\")/git.calls\"\nexec git \"$@\"\n");
        chmod("$this->tmp/git-noted", 0755);
        config(['deploy.git' => "$this->tmp/git-noted"]);
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $this->assertSame('deployed', $this->deployer()->deploy()['result']);

        $calls = file_get_contents("$this->tmp/git.calls");
        $this->assertStringContainsString("fetch gc.auto=0 maintenance.auto=false\n", $calls);
        $this->assertStringContainsString("merge gc.auto=0 maintenance.auto=false\n", $calls);
    }

    public function test_dry_run_and_status_change_nothing(): void
    {
        $before = $this->headOf($this->server);
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $plan = $this->deployer()->plan();
        $this->assertFalse($plan['up_to_date']);
        $this->assertSame(['M app.php'], $plan['files']);
        $this->assertStringContainsString('feat: v2', $plan['latest']);
        $this->assertSame([$before, $this->headOf($this->dev)], [$plan['deployed_sha'], $plan['latest_sha']]);

        $this->assertSame('dry_run', $this->deployer()->deploy(true)['result']);
        $this->assertSame($before, $this->headOf($this->server));
        $this->assertSame("v1\n", file_get_contents("$this->server/app.php"));
        $this->assertNull($this->deployer()->last());
    }

    public function test_a_commit_fetched_while_the_deploy_runs_waits_for_the_next_deploy(): void
    {
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');
        $planned = $this->headOf($this->dev);
        $moved = false;

        $summary = $this->deployer()->deploy(false, false, function (string $line) use (&$moved) {
            if (!$moved && str_contains($line, 'commit(s):')) {
                $moved = true;
                // master moves on while the deploy runs, and a status call (it fetches too) brings the commit in.
                $this->write('composer.lock', "{\"packages\":[]}\n");
                $this->commit('chore: deps');
                $this->deployer()->plan();
            }
        });

        $this->assertTrue($moved);
        $this->assertSame('deployed', $summary['result']);
        $this->assertSame($planned, $this->headOf($this->server));
        $this->assertFileDoesNotExist("$this->server/composer.calls");

        $this->assertSame('deployed', $this->deployer()->deploy()['result']);
        $this->assertSame($this->headOf($this->dev), $this->headOf($this->server));
        $this->assertStringStartsWith('install --no-dev', file_get_contents("$this->server/composer.calls"));
    }

    public function test_up_to_date_reports_local_edits_without_blocking(): void
    {
        file_put_contents("$this->server/app.php", "wip\n");

        $plan = $this->deployer()->plan();

        $this->assertTrue($plan['up_to_date']);
        $this->assertTrue($plan['ok']);
        $this->assertSame(['app.php' => Deployer::DIFFERS], $plan['local_changes']);
        $this->assertSame('up_to_date', $this->deployer()->deploy()['result']);
        $this->assertSame("wip\n", file_get_contents("$this->server/app.php"));
    }

    public function test_a_commit_made_on_the_server_blocks(): void
    {
        file_put_contents("$this->server/local.php", "x\n");
        $this->sh(['git', 'add', 'local.php'], $this->server);
        $this->sh(['git', 'commit', '-q', '-m', 'server-only'], $this->server);
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $summary = $this->deployer()->deploy();

        $this->assertSame('refused', $summary['result']);
        $this->assertStringContainsString('server-only', $summary['blocked'][0]);
    }

    public function test_not_a_checkout_and_one_deploy_at_a_time(): void
    {
        $plain = "$this->tmp/plain";
        mkdir($plain);
        $this->assertFalse((new Deployer($plain, "$this->tmp/state"))->plan()['ok']);

        mkdir("$this->tmp/state");
        $lock = fopen("$this->tmp/state/deploy.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            $this->assertTrue($this->deployer()->isRunning());
            $this->assertSame('refused', $this->deployer()->deploy()['result']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertFalse($this->deployer()->isRunning());
    }

    public function test_mcp_tool_status_output_and_refusal_while_running(): void
    {
        $this->app->instance(Deployer::class, $this->deployer());
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        BigCatsServer::tool(DeployTool::class, [])->assertSee('"up_to_date":false')->assertSee('feat: v2')->assertSee('"last":null');
        BigCatsServer::tool(DeployTool::class, ['action' => 'rollback'])->assertHasErrors();
        BigCatsServer::tool(DeployTool::class, ['output' => '../../.env'])->assertHasErrors();
        BigCatsServer::tool(DeployTool::class, ['output' => '20261213-100000-abcdef'])->assertHasErrors(['no run 20261213-100000-abcdef']);

        mkdir("$this->tmp/state/runs", 0777, true);
        file_put_contents("$this->tmp/state/runs/20261213-100000-abcdef.log", "Deployed.\n");
        BigCatsServer::tool(DeployTool::class, ['output' => '20261213-100000-abcdef'])->assertSee('"running":false')->assertSee('Deployed.');

        $lock = fopen("$this->tmp/state/deploy.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            BigCatsServer::tool(DeployTool::class, ['action' => 'deploy'])->assertHasErrors(['a deploy is running']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_command_sends_the_note_for_an_mcp_run(): void
    {
        $this->app->instance(Deployer::class, $this->deployer());
        $notes = Mockery::mock(McpNotifier::class);
        $notes->shouldReceive('applied')->once()->with('deploy', '20261213-100000-abcdef', Mockery::on(fn ($lines) => str_starts_with($lines[0], 'deployed: ')));
        $this->app->instance(McpNotifier::class, $notes);
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $this->artisan('deploy', ['--run' => '20261213-100000-abcdef'])->assertExitCode(0);
        $this->artisan('deploy', ['--status' => true])->assertExitCode(0);
    }

    public function test_a_note_that_fails_after_the_update_does_not_fail_the_command(): void
    {
        $this->app->instance(Deployer::class, $this->deployer());
        $notes = Mockery::mock(McpNotifier::class);
        // What a deploy that changed the notifier's code can do to the command still running the old code.
        $notes->shouldReceive('applied')->once()->andThrow(new \Error('Class "App\\Mcp\\Gone" not found'));
        $this->app->instance(McpNotifier::class, $notes);
        $this->write('app.php', "v2\n");
        $this->commit('feat: v2');

        $this->artisan('deploy', ['--run' => '20261213-100000-abcdef'])->expectsOutputToContain('Telegram note not sent')->assertExitCode(0);
        $this->assertSame('deployed', $this->deployer()->last()['result']);
    }

    private function write(string $path, string $content): void
    {
        @mkdir(dirname("$this->dev/$path"), 0777, true);
        file_put_contents("$this->dev/$path", $content);
    }

    private function commit(string $message): void
    {
        $this->sh(['git', 'add', '-A'], $this->dev);
        $this->sh(['git', 'commit', '-q', '-m', $message], $this->dev);
        if (is_dir("$this->tmp/origin.git/refs")) {
            $this->sh(['git', 'push', '-q', 'origin', 'master'], $this->dev, false);
        }
    }

    private function headOf(string $dir): string
    {
        return $this->sh(['git', 'rev-parse', 'HEAD'], $dir);
    }

    private function sh(array $cmd, string $cwd, bool $mustSucceed = true): string
    {
        $p = new Process($cmd, $cwd, ['GIT_AUTHOR_NAME' => 't', 'GIT_AUTHOR_EMAIL' => 't@t', 'GIT_COMMITTER_NAME' => 't', 'GIT_COMMITTER_EMAIL' => 't@t']);
        $p->run();
        if ($mustSucceed && !$p->isSuccessful()) {
            $this->fail(implode(' ', $cmd) . ': ' . $p->getErrorOutput());
        }

        return trim($p->getOutput());
    }
}
