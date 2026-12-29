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
use App\Modules\Checkout\DirectWithdrawals;
use App\Modules\Demo\DemoWorld;
use App\Modules\Demo\OpenDemo;
use App\Modules\Limits\Limits;
use App\Modules\Providers\Integrations;
use App\Modules\Providers\Standard\ResultMessages;
use App\Modules\Providers\Standard\TestSite;
use App\Modules\Tenancy\Branding;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\ProviderView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Only when LALAPAY_DEMO is on: a page with all demo sign-ins, and pretend betting sites. A demo betting site does what a real
 * one would do on its own server: it takes the money of a withdrawal, asks for a payment page and sends its player there.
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

        return $this->in($slug, function () use ($request, $slug): Response|RedirectResponse {
            $direction = $request->input('direction') === 'WITHDRAWAL' ? 'WITHDRAWAL' : 'DEPOSIT';
            $player = self::who($request);
            $cur = trim(Settings::currency());
            $on = DemoWorld::integration();
            $standard = Integrations::tellsResults(app(Integrations::class)->get($on));
            $order = 'DEMO-'.strtoupper(Str::random(8));
            $taken = false;
            try {
                $typed = str_replace([',', ' '], '', (string) $request->input('amount'));
                $amount = $typed === '' && $direction === 'DEPOSIT' && $standard ? null : Money::parse(['amount' => str_contains($typed, '.') ? $typed : $typed.'.00', 'currency' => $cur], $cur);
                $key = DemoWorld::key();
                // A withdrawal starts at the betting site: it checks the balance and takes the money, before it calls Lala Pay.
                if ($direction === 'WITHDRAWAL' && $standard && $amount !== null) {
                    if (! TestSite::take($on, $player, $amount, $order)) {
                        return $this->page($request, $slug, problem: 'You do not have so much balance.');
                    }
                    $taken = true;
                    if ($request->input('form') === 'own') {
                        app(DirectWithdrawals::class)->create($key, $order, $player, DemoWorld::PLAYERS[$player], $amount, (string) $request->input('method'), (string) $request->input('number'), (string) $request->input('holder'), ['from' => 'demo betting site']);

                        return redirect("/demo/bet/$slug?order=$order", 303);
                    }
                }
                $s = app(CheckoutSessions::class)->open($key, ['direction' => $direction, 'player_id' => $player, 'player_name' => DemoWorld::PLAYERS[$player], 'amount_policy' => $amount === null ? self::anyAmount($cur) : ['type' => 'FIXED', 'amount' => $amount->amount],
                    'currency' => $cur, 'allowed_methods' => null, 'return_context' => ['from' => 'demo betting site'], 'payout_destination' => null, 'locale' => null] + ($standard ? ['return_url' => Pages::origin()."/demo/bet/$slug?order=$order"] : []), $order);
            } catch (DomainError $e) {
                if ($taken) {
                    TestSite::giveBack($on, $order, $player);
                }
                $env = $e->envelope('');

                return $this->page($request, $slug, problem: match ($e->errorCode) {
                    'LIMIT_EXCEEDED' => 'This amount is too small or too large.', 'SERVICE_UNAVAILABLE' => 'Payments are stopped at the moment.', 'VALIDATION_FAILED' => $request->input('form') === 'own' ? 'Please check the amount and the account number.' : 'Please write an amount like 500 or 500.00.', default => $env['message']
                });
            }
            $url = ProviderApi::checkoutUrl((string) $s['token']);

            // The standard way is a full page of its own. The older connection shows the payment inside the page of the betting site.
            return $standard ? redirect()->away($url, 303) : $this->page($request, $slug, window: $url);
        });
    }

    /** @return array{type: string, min: string, max: string} */
    private static function anyAmount(string $currency): array
    {
        $min = Money::db((string) (Limits::value('deposit_min') ?? '1.00'), $currency);
        $max = Money::db((string) (Limits::value('deposit_max') ?? '100000.00'), $currency);

        return ['type' => 'RANGE', 'min' => $min->amount, 'max' => $max->amount];
    }

    public function player(Request $request, string $slug): RedirectResponse
    {
        Pages::sameSite($request);
        $p = (string) $request->input('player');

        return redirect("/demo/bet/$slug", 303)->withCookie(Cookie::create('lp_demo_player', array_key_exists($p, DemoWorld::PLAYERS) ? $p : 'demo-abebe', time() + 86400, '/demo', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));
    }

    private function page(Request $request, string $slug, ?string $window = null, ?string $problem = null): Response
    {
        $player = self::who($request);
        $integration = DemoWorld::integration();
        $wallet = DB::table('sim_wallets')->where(['integration_id' => $integration, 'player_id' => $player])->first();
        $rows = [];
        foreach (['DEPOSIT', 'WITHDRAWAL'] as $kind) {
            foreach (ProviderView::query($kind)->whereIn('x.player_ref_id', T::q('player_refs')->where(['integration_id' => $integration, 'provider_player_id' => $player])->select('id'))->orderByDesc('x.id')->limit(8)->get() as $x) {
                $rows[] = ProviderView::status($x);
            }
        }
        usort($rows, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
        // The demo has more than one address, but the payment page always opens on the main one.
        $checkout = Pages::origin((string) (config('lalapay.urls.checkout') ?: config('lalapay.urls.app')));
        $pay = "'self'".($checkout === '' ? '' : ' '.$checkout);

        return response()->view('demo.bet', ['title' => Settings::tenant()->name, 'brand' => Branding::wire(), 'slug' => $slug, 'player' => $player, 'players' => DemoWorld::PLAYERS, 'wallet' => $wallet, 'currency' => trim(Settings::currency()), 'rows' => array_slice($rows, 0, 8), 'window' => $window, 'problem' => $problem,
            'result' => $this->result($integration, $player, (string) $request->query('order')), 'standard' => Integrations::tellsResults(app(Integrations::class)->get($integration)), 'methods' => Methods::query()->orderBy('m.sort_order')->get()->filter(static fn (object $m): bool => Methods::usable($m, 'WITHDRAWAL'))->mapWithKeys(static fn (object $m): array => [$m->code => Methods::name($m)])->all(), 'old' => array_filter($request->only(['amount', 'method', 'number', 'holder']), is_string(...)),
            'open' => OpenDemo::on()], $problem === null ? 200 : 422)
            ->header('Content-Security-Policy', SecurityHeaders::policy("'none'", $pay, $pay))->header('Cache-Control', 'no-store, private');
    }

    /**
     * The player came back from the payment page. The betting site shows what its own server was told, not what the address says.
     *
     * @return array{kind: string, tone: string, text: string}|null
     */
    private function result(int $integration, string $player, string $order): ?array
    {
        $s = preg_match('/^DEMO-[A-Z0-9]{8}$/', $order) === 1 ? app(CheckoutSessions::class)->ofOrder($integration, $order) : null;
        if ($s === null || T::find('player_refs', (int) $s->player_ref_id)->provider_player_id !== $player) {
            return null;
        }
        $m = ResultMessages::last($s);
        $kind = $s->direction === 'DEPOSIT' ? 'Deposit' : 'Withdrawal';
        $back = $s->direction === 'DEPOSIT' ? '' : ' Your balance is back.';

        return ['kind' => $kind] + match ($m['result'] ?? null) {
            null => ['tone' => 'info', 'text' => 'We are waiting for the result. Reload this page in a moment.'],
            'SUCCESS' => ['tone' => 'good', 'text' => number_format((float) $m['final_amount']['amount'], 2).' '.$m['final_amount']['currency'].($s->direction === 'DEPOSIT' ? ' was added to your balance.' : ' was sent to your bank account.')],
            'CANCELLED' => ['tone' => 'info', 'text' => 'It was cancelled.'.$back],
            'EXPIRED' => ['tone' => 'warn', 'text' => 'The time is over.'.$back],
            default => ['tone' => 'bad', 'text' => 'It did not work.'.$back],
        };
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
