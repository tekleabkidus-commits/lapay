<?php

declare(strict_types=1);

namespace App\Http\Site;

use App\Kernel\Http\SecurityHeaders;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Demo\OpenDemo;
use App\Modules\Files\Files;
use App\Modules\Tenancy\Branding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Hands out the empty page each app starts in. Nothing about a person or an amount is ever in this page. */
final class Apps
{
    public function agent(string $slug): Response
    {
        return $this->page('agent', 'Agent', manifest: "/agents/$slug/app.webmanifest");
    }

    public function office(): Response
    {
        return $this->page('office', 'Company office');
    }

    public function admin(): Response
    {
        return $this->page('admin', 'Administration');
    }

    public function developers(): Response
    {
        $r = $this->page('developers', 'Developers', frames: "'self'".$this->checkoutOrigin());
        // The guides are public; only the signed-in part is not for search engines.
        if (! request()->is('developers/c', 'developers/c/*') && ! config('lalapay.demo')) {
            $r->headers->remove('X-Robots-Tag');
        }

        return $r;
    }

    /** Only the saved websites of this company may put the payment window into their page. */
    public function checkout(string $slug): Response
    {
        $t = DB::table('tenants')->where('slug', $slug)->first(['id', 'is_demo']);
        $parents = $t === null ? [] : DB::table('iframe_allowed_origins')->where('tenant_id', $t->id)->pluck('origin')->all();
        // The developer portal shows windows of test companies.
        if ($t?->is_demo) {
            $parents[] = "'self'";
            $parents[] = Pages::origin();
        }
        $r = $this->page('checkout', 'Payment', parents: $parents === [] ? "'none'" : implode(' ', array_unique($parents)));
        $r->headers->set('Referrer-Policy', 'no-referrer');
        // The same empty page for every player of this company, so the network in front of us may hand it out for a minute.
        $r->headers->set('Cache-Control', 'public, max-age=0, s-maxage=60');

        return $r;
    }

    /** Lets a phone keep the agent app like any other app, with the name and picture of the company. */
    public function manifest(string $slug): JsonResponse
    {
        $id = DB::table('tenants')->where('slug', $slug)->value('id') ?? abort(404);
        $b = Ctx::as((int) $id, static fn (): array => Branding::wire(), Ctx::actor());
        $name = (string) ($b['agent_portal_display_name'] ?? $b['brand_name']);
        $icons = $b['app_icon_url'] === null ? [] : [['src' => $b['app_icon_url'], 'sizes' => 'any', 'purpose' => 'any']];

        return response()->json(['id' => "/agents/$slug/", 'name' => $name, 'short_name' => mb_substr((string) ($b['short_name'] ?? $name), 0, 12), 'start_url' => "/agents/$slug/", 'scope' => "/agents/$slug/", 'display' => 'standalone',
            'background_color' => '#f6f6f3', 'theme_color' => $b['primary_color'] ?? '#1f4d3a',
            'icons' => [...$icons, ['src' => '/icons/192.png', 'sizes' => '192x192', 'type' => 'image/png'], ['src' => '/icons/512.png', 'sizes' => '512x512', 'type' => 'image/png'], ['src' => '/icons/maskable.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable']]],
            200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=300']);
    }

    /** Logos and icons. Any other file answers "not found" here, whoever asks. */
    public function picture(string $ref): \Symfony\Component\HttpFoundation\Response
    {
        $f = DB::table('files')->where(['public_ref' => $ref, 'class' => 'BRANDING', 'status' => 'AVAILABLE'])->first() ?? abort(404);
        $used = DB::table('tenant_branding')->where('tenant_id', $f->tenant_id)->where(static function ($q) use ($ref): void {
            foreach (Branding::PICTURES as $k) {
                $q->orWhere($k, $ref);
            }
        })->exists();
        $used || abort(404);
        $r = Ctx::as((int) $f->tenant_id, static fn (): \Symfony\Component\HttpFoundation\Response => Files::stream($f), Ctx::actor());
        $r->headers->set('Cache-Control', 'public, max-age=86400');

        return $r;
    }

    private function page(string $app, string $title, ?string $manifest = null, string $parents = "'none'", string $frames = "'none'"): Response
    {
        return response()->view('app', ['app' => $app, 'title' => $title, 'manifest' => $manifest, 'open' => OpenDemo::on()])
            ->header('Content-Security-Policy', SecurityHeaders::policy($parents, $frames))->header('Cache-Control', 'no-cache, private')->header('X-Robots-Tag', 'noindex');
    }

    private function checkoutOrigin(): string
    {
        $o = Pages::origin((string) config('lalapay.urls.checkout'));

        return $o === '' ? '' : ' '.$o;
    }
}
