<?php

declare(strict_types=1);

namespace App\Http\Site;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Alerts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** The public website of Lala Pay. */
final class Pages
{
    /** path => [view, title, description] */
    public const ALL = [
        '' => ['home', 'Payments for betting sites in Ethiopia', 'One integration connects a betting site to agents with Telebirr, CBE, M-Pesa and bank accounts.'],
        'how-it-works' => ['how', 'How it works', 'What happens in a deposit and in a withdrawal, step by step.'],
        'operators' => ['operators', 'For betting companies', 'Your own brand, your own agents, your own rules.'],
        'agents' => ['agents', 'For agents', 'Payments come to you, step by step, with a balance you can always check.'],
        'security' => ['security', 'Security and trust', 'How money, access and player data are protected.'],
        'contact' => ['contact', 'Contact', 'Talk to us.'],
    ];

    public const TOPICS = ['demo' => 'I want to see a demo', 'operator' => 'I run a betting site', 'agent' => 'I want to be an agent', 'integration' => 'I have a technical question', 'other' => 'Something else'];

    public function show(Request $request): Response
    {
        [$view, $title, $about] = self::ALL[trim($request->path(), '/')] ?? abort(404);
        $r = response()->view("site.$view", ['title' => $title, 'about' => $about, 'topic' => array_key_exists($t = $request->query('topic', ''), self::TOPICS) ? $t : '', 'sent' => $request->query('sent') === '1', 'errors' => [], 'old' => []]);
        config('lalapay.demo') && $r->header('X-Robots-Tag', 'noindex');

        return $r;
    }

    public function contact(Request $request): Response|RedirectResponse
    {
        self::sameSite($request);
        $v = Validator::make($request->only(['name', 'email', 'company', 'topic', 'message', 'website']), ['name' => 'required|string|min:2|max:120', 'email' => 'required|string|email|max:200', 'company' => 'nullable|string|max:120', 'topic' => 'required|string|in:'.implode(',', array_keys(self::TOPICS)), 'message' => 'required|string|min:10|max:4000']);
        if ($v->fails()) {
            [$view, $title, $about] = self::ALL['contact'];

            return response()->view("site.$view", ['title' => $title, 'about' => $about, 'topic' => (string) $request->input('topic'), 'sent' => false, 'errors' => $v->errors()->keys(), 'old' => array_filter($request->only(['name', 'email', 'company', 'message']), is_string(...))], 422);
        }
        // A field people cannot see. Programs that fill in everything are thanked and forgotten.
        if ((string) $request->input('website') === '') {
            $d = $v->validated();
            DB::table('contact_messages')->insert(['name' => trim($d['name']), 'email' => trim($d['email']), 'company' => $d['company'] ?? null, 'topic' => $d['topic'], 'message' => trim($d['message'])]);
            Alerts::raise('P3', 'website_message', 'new', 'A new message from the website is waiting.', ['topic' => $d['topic']]);
        }

        return redirect('/contact?sent=1', 303);
    }

    /** These pages have no sign-in to steal, but other websites should still not be able to post into them. */
    public static function sameSite(Request $request): void
    {
        $from = $request->headers->get('Origin');
        if ($from === null || parse_url($from, PHP_URL_HOST) !== $request->getHost()) {
            throw DomainError::because('FORBIDDEN');
        }
    }

    public static function origin(?string $url = null): string
    {
        $p = parse_url($url ?? (string) config('lalapay.urls.app'));

        return isset($p['scheme'], $p['host']) ? $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '') : '';
    }
}
