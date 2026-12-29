<?php

declare(strict_types=1);

use App\Modules\Notify\SendPush;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;
use Tests\World;

it('sends a phone notification and forgets phones that are gone', function (): void {
    $w = World::make();
    $agent = $w->agent();
    $keys = VAPID::createVapidKeys();
    config(['lalapay.push' => ['public' => $keys['publicKey'], 'private' => $keys['privateKey'], 'subject' => 'https://lalapay.test']]);
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([new Response(201), new Response(410)]));
    $stack->push(Middleware::history($sent));
    app()->bind(Client::class, fn () => new Client(['handler' => $stack, 'http_errors' => false]));
    $w->enter();
    $url = 'https://push.example.test/'.uniqid();
    $phone = VAPID::createVapidKeys();
    $id = (int) DB::table('push_subscriptions')->insertGetId(['tenant_id' => $w->tenant, 'agent_id' => $agent, 'endpoint' => $url, 'p256dh' => $phone['publicKey'], 'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]);
    $message = ['type' => 'DEPOSIT_SUBMITTED', 'title' => 'New deposit', 'body' => '500.00 ETB', 'link' => '/deposits'];
    (new SendPush($w->tenant, $id, $message, (string) Str::uuid()))->handle();
    expect($sent)->toHaveCount(1)->and((string) $sent[0]['request']->getUri())->toBe($url)->and((string) $sent[0]['request']->getBody())->not->toContain('500.00');
    expect(DB::table('push_subscriptions')->where('id', $id)->exists())->toBeTrue();
    (new SendPush($w->tenant, $id, $message, (string) Str::uuid()))->handle();
    expect(DB::table('push_subscriptions')->where('id', $id)->exists())->toBeFalse();
    expect(DB::table('notification_deliveries')->where('agent_id', $agent)->where('channel', 'PUSH')->pluck('status')->all())->toBe(['SENT', 'FAILED']);
});
