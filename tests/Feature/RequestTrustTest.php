<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** What of a request is believed: its address, the webhook's token, a guest at a page that needs a sign-in. */
class RequestTrustTest extends TestCase
{
    #[TestWith(['api.abysim.com'])]
    #[TestWith(['x.on-forge.com'])]
    #[TestWith(['x.on-vapor.com'])]
    public function test_the_callers_address_is_not_taken_from_a_header(string $host): void
    {
        Route::get('/test-ip', fn (Request $request) => [$request->ip(), $request->isSecure()]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->getJson("http://$host/test-ip", ['X-Forwarded-For' => '149.154.160.1', 'X-Forwarded-Proto' => 'https'])
            ->assertExactJson(['203.0.113.5', false]);
    }

    public function test_a_guest_is_sent_to_the_admin_login(): void
    {
        $this->get('/user')->assertRedirect(route('filament.admin.auth.login'));
        $this->getJson('/user')->assertStatus(401);
    }

    #[TestWith(['123456:abc', '123456:abd', 400])]
    #[TestWith(['123456:abc', '0', 400])]
    #[TestWith(['', '0', 400])]
    #[TestWith([null, '0', 400])]
    #[TestWith(['123456:abc', '123456:abc', 200])]
    public function test_the_webhook_needs_the_bots_token(?string $token, string $given, int $status): void
    {
        config(['telegram.bot.api_token' => $token]);
        $bot = \Mockery::mock(\Longman\TelegramBot\Telegram::class);
        $bot->shouldReceive('handle')->times($status === 200 ? 1 : 0)->andReturn(true);
        $this->app->instance(\Longman\TelegramBot\Telegram::class, $bot);

        $this->withoutMiddleware()->postJson("/telegram/webhook/$given")->assertStatus($status);
    }
}
