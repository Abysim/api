<?php

namespace Tests\Feature\Filament;

use App\Filament\Logs\ViewLog;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Auth\Login;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Saade\FilamentLaravelLog\FilamentLaravelLogPlugin;
use Tests\TestCase;

/**
 * What the panel gives without a login, and which files its Logs page opens.
 */
class PanelAccessTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->storage = sys_get_temp_dir() . '/panel-test-' . getmypid() . '-' . uniqid();
        mkdir($this->storage . '/logs/old', 0777, true);
        mkdir($this->storage . '/logs-other', 0777, true);
        file_put_contents($this->storage . '/logs/laravel-2026-12-31.log', 'a log line');
        file_put_contents($this->storage . '/logs/old/laravel.log', 'an old log line');
        file_put_contents($this->storage . '/logs/.gitignore', '*');
        file_put_contents($this->storage . '/.env', 'APP_KEY=secret');
        file_put_contents($this->storage . '/logs-other/other.log', 'not a log of ours');
        symlink($this->storage . '/.env', $this->storage . '/logs/link.log');
        symlink($this->storage, $this->storage . '/logs/up');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        FilamentLaravelLogPlugin::get()->logDirs([$this->storage . '/logs']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storage));
        parent::tearDown();
    }

    private function signIn(): void
    {
        $user = new User(['name' => 'admin', 'email' => 'a@example.com']);
        $user->id = 1;
        $this->actingAs($user);
    }

    public static function uploadFields(): array
    {
        return [['data.email'], ['data.password'], ['data'], ['data.remember'], ['anything'], ['componentFileAttachments.data.email']];
    }

    /** Livewire gives out a signed address for an upload to whoever may start one. */
    #[DataProvider('uploadFields')]
    public function test_a_guest_cannot_start_an_upload_on_the_login_page(string $field): void
    {
        Livewire::test(Login::class)
            ->call('_startUpload', $field, [['name' => 'a.jpg', 'size' => 100, 'type' => 'image/jpeg']], false)
            ->assertForbidden()
            ->assertNotDispatched('upload:generatedSignedUrl');
    }

    public function test_the_panel_uses_our_logs_page_and_only_for_the_admin(): void
    {
        $this->assertContains(ViewLog::class, Filament::getPanel('admin')->getPages());
        $this->assertNotContains(\Saade\FilamentLaravelLog\Pages\ViewLog::class, Filament::getPanel('admin')->getPages());

        $this->get('/admin/logs')->assertRedirect('/admin/login');
    }

    public function test_the_logs_page_opens_and_empties_a_log(): void
    {
        $this->signIn();
        foreach (['laravel-2026-12-31.log' => 'a log line', 'old/laravel.log' => 'an old log line'] as $name => $content) {
            $file = realpath($this->storage) . '/logs/' . $name;

            Livewire::test(ViewLog::class)->set('logFile', $file)->call('refresh')
                ->assertDispatched('logContentUpdated', content: $content)
                ->assertSet('logFile', $file)
                ->call('clear');

            $this->assertSame('', file_get_contents($file));
        }
    }

    public static function otherFiles(): array
    {
        return [
            'up from the folder' => ['/logs/../.env'],
            'up through a subfolder' => ['/logs/old/../../.env'],
            'a link to another file' => ['/logs/link.log'],
            'through a link to another folder' => ['/logs/up/.env'],
            'outside' => ['/.env'],
            'a folder with a similar name' => ['/logs-other/other.log'],
            'a hidden file' => ['/logs/.gitignore'],
            'the folder' => ['/logs'],
            'no such file' => ['/logs/new.log'],
        ];
    }

    #[DataProvider('otherFiles')]
    public function test_the_logs_page_neither_opens_nor_empties_another_file(string $path): void
    {
        $this->signIn();
        $file = $this->storage . $path;
        $before = is_file($file) ? file_get_contents($file) : null;

        Livewire::test(ViewLog::class)->set('logFile', $file)->call('refresh')
            ->assertDispatched('logContentUpdated', content: '')
            ->assertSet('logFile', null);
        Livewire::test(ViewLog::class)->set('logFile', $file)->call('clear')->assertSet('logFile', null);

        $this->assertSame($before, is_file($file) ? file_get_contents($file) : null);
    }
}
