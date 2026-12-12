<?php

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\VerifyApiToken;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class VerifyApiTokenTest extends TestCase
{
    private function respond(?string $token, ?string $name = null): int
    {
        $request = Request::create('/x');
        $token !== null && $request->headers->set('Authorization', "Bearer $token");
        $next = fn () => new Response('ok');
        $args = $name === null ? [$request, $next] : [$request, $next, $name];

        return (new VerifyApiToken())->handle(...$args)->getStatusCode();
    }

    public function test_default_name_uses_the_translation_qa_token(): void
    {
        config(['services.tqa.token' => 'tqa-token', 'services.photo_filter.token' => 'pf-token']);

        $this->assertSame(200, $this->respond('tqa-token'));
        $this->assertSame(401, $this->respond('pf-token'));
        $this->assertSame(401, $this->respond(null));
    }

    public function test_named_token_is_separate_and_fails_closed(): void
    {
        config(['services.tqa.token' => 'tqa-token', 'services.photo_filter.token' => 'pf-token']);
        $this->assertSame(200, $this->respond('pf-token', 'photo_filter'));
        $this->assertSame(401, $this->respond('tqa-token', 'photo_filter'));

        config(['services.photo_filter.token' => '']);
        $this->assertSame(401, $this->respond('', 'photo_filter'));
    }
}
