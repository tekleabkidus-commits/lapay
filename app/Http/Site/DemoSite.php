<?php

declare(strict_types=1);

namespace App\Http\Site;

use App\Http\Provider\ProviderApi;
use App\Kernel\Errors\DomainError;
use App\Kernel\Http\SecurityHeaders;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Demo\DemoWorld;
use App\Modules\Demo\OpenDemo;
use App\Modules\Tenancy\Branding;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\ProviderView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Only when LALAPAY_DEMO is on: a page with all demo sign-ins, and pretend betting sites. A demo betting site does what a real
 * one would do on its own server: it asks for a payment window and shows it to its player.
 */
final class DemoSite
{
    /** As a middleware: without the switch and a good key these addresses do not exist. */
    public function handle(Request $request, \Closure $next): mixed
    {
        self::on() || abort(404);
        $r = $next($request);
        $r->headers->set('X-Robots-Tag', 'noindex');

        return $r;
    }

    public function door(Request $request): Response
    {
        if (! self::inside($request)) {
            return response()->view('demo.door', ['title' => 'Demo', 'wrong' => $request->query('wrong') === '1']);
        }

        return response()->view('demo.accounts', ['title' => 'Demo', 'world' => DemoWorld::accounts(), 'password' => DemoWorld::password(), 'own' => DemoWorld::ownAdmin(), 'open' => OpenDemo::on(), 'left' => 30 - time() % 30])->header('Cache-Control', 'no-store, private');
    }

    public function open(Request $request): RedirectResponse
    {
        Pages::sameSite($request);
        $ok = hash_equals((string) config('lalapay.demo_key'), trim((string) $request->input('key')));
        $r = redirect($ok ? '/demo' : '/demo?wrong=1', 303);

        return $ok ? $r->withCookie(Cookie::create('lp_demo', self::pass(), time() + 30 * 86400, '/demo', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX)) : $r;
    }

    public function site(Request $request, string $slug): Response|RedirectResponse
    {
        return self::inside($request) ? $this->in($slug, fn (): Response => $this->page($request, $slug)) : redirect('/demo');
    }

    public function pay(Request $request, string $slug): Response|RedirectResponse
    {
        if (! self::inside($request)) {
            return redirect('/demo');
        }
        Pages::sameSite($request);

        return $this->in($slug, function () use ($request, $slug): Response {
            $direction = $request->input('direction') === 'WITHDRAWAL' ? 'WITHDRAWAL' : 'DEPOSIT';
            $cur = trim(Settings::currency());
            try {
                $amount = Money::parse(['amount' => str_contains($a = str_replace([',', ' '], '', (string) $request->input('amount')), '.') ? $a : $a.'.00', 'currency' => $cur], $cur);
                $key = T::q('api_credentials')->where('status', 'ACTIVE')->whereNull('overlap_until')->orderBy('id')->first() ?? throw DomainError::because('SERVICE_UNAVAILABLE');
                $s = app(CheckoutSessions::class)->create($key, ['direction' => $direction, 'player_id' => self::who($request), 'player_name' => DemoWorld::PLAYERS[self::who($request)], 'amount_policy' => ['type' => 'FIXED', 'amount' => $amount->amount],
                    'currency' => $cur, 'allowed_methods' => null, 'return_context' => ['from' => 'demo betting site'], 'payout_destination' => null, 'locale' => null]);
            } catch (DomainError $e) {
                $env = $e->envelope('');

                return $this->page($request, $slug, problem: match ($e->errorCode) {
                    'LIMIT_EXCEEDED' => 'This amount is too small or too large.', 'SERVICE_UNAVAILABLE' => 'Payments are stopped at the moment.', 'VALIDATION_FAILED' => 'Please write an amount like 500 or 500.00.', default => $env['message']
                });
            }

            return $this->page($request, $slug, window: ProviderApi::checkoutUrl($s['token']), direction: $direction);
        });
    }

    public function player(Request $request, string $slug): RedirectResponse
    {
        Pages::sameSite($request);
        $p = (string) $request->input('player');

        return redirect("/demo/bet/$slug", 303)->withCookie(Cookie::create('lp_demo_player', array_key_exists($p, DemoWorld::PLAYERS) ? $p : 'demo-abebe', time() + 86400, '/demo', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));
    }

    private function page(Request $request, string $slug, ?string $window = null, ?string $direction = null, ?string $problem = null): Response
    {
        $player = self::who($request);
        $integration = (int) T::q('tenant_provider_integrations')->orderBy('id')->value('id');
        $wallet = DB::table('sim_wallets')->where(['integration_id' => $integration, 'player_id' => $player])->first();
        $rows = [];
        foreach (['DEPOSIT', 'WITHDRAWAL'] as $kind) {
            foreach (ProviderView::query($kind)->whereIn('x.player_ref_id', T::q('player_refs')->where(['integration_id' => $integration, 'provider_player_id' => $player])->select('id'))->orderByDesc('x.id')->limit(8)->get() as $x) {
                $rows[] = ProviderView::status($x);
            }
        }
        usort($rows, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
        $checkout = Pages::origin((string) config('lalapay.urls.checkout'));

        return response()->view('demo.bet', ['title' => Settings::tenant()->name, 'brand' => Branding::wire(), 'slug' => $slug, 'player' => $player, 'players' => DemoWorld::PLAYERS, 'wallet' => $wallet, 'currency' => trim(Settings::currency()), 'rows' => array_slice($rows, 0, 8), 'window' => $window, 'direction' => $direction, 'problem' => $problem, 'open' => OpenDemo::on()], $problem === null ? 200 : 422)
            ->header('Content-Security-Policy', SecurityHeaders::policy("'none'", "'self'".($checkout === '' ? '' : ' '.$checkout)))->header('Cache-Control', 'no-store, private');
    }

    /**
     * @template R
     *
     * @param  callable(): R  $f
     * @return R
     */
    private function in(string $slug, callable $f): mixed
    {
        $id = DB::table('tenants')->where(['slug' => $slug, 'is_demo' => true, 'status' => 'ACTIVE'])->value('id') ?? abort(404);

        return Ctx::as((int) $id, $f, Actor::system());
    }

    private static function who(Request $request): string
    {
        $p = (string) $request->cookies->get('lp_demo_player');

        return array_key_exists($p, DemoWorld::PLAYERS) ? $p : 'demo-abebe';
    }

    public static function inside(Request $request): bool
    {
        return OpenDemo::on() || (self::on() && hash_equals(self::pass(), (string) $request->cookies->get('lp_demo')));
    }

    public static function on(): bool
    {
        return config('lalapay.demo') && strlen((string) config('lalapay.demo_key')) >= 12;
    }

    private static function pass(): string
    {
        return hash_hmac('sha256', 'demo:'.config('lalapay.demo_key'), (string) config('app.key'));
    }
}
