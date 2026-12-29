<?php

declare(strict_types=1);

namespace App\Modules\Ops;

use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/** Serious problems reach the platform owner by e-mail and Telegram, even when nobody looks at a screen. */
final class SendAlert implements EventHandler
{
    public function handle(Event $event): void
    {
        $a = DB::table('ops_alerts')->where('id', $event->resourceId)->first();
        if ($a === null || $a->sent_at !== null || $a->severity === 'P3') {
            return;
        }
        $company = $a->tenant_id === null ? 'Platform' : (string) DB::table('tenants')->where('id', $a->tenant_id)->value('name');
        self::send("[{$a->severity}] $company: {$a->title}", "Code: {$a->code}\nTime: {$a->created_at}\nDetails: {$a->detail}\n\nOpen the health page in the platform admin: ".rtrim((string) config('lalapay.urls.app'), '/').'/admin/health');
        DB::table('ops_alerts')->where('id', $a->id)->update(['sent_at' => DB::raw('now()')]);
    }

    public static function send(string $subject, string $text): void
    {
        $c = config('lalapay.alerts');
        if (is_string($c['email'] ?? null) && $c['email'] !== '') {
            Mail::raw($text, static fn ($m) => $m->to(array_map(trim(...), explode(',', $c['email'])))->subject($subject));
        }
        if (is_string($c['telegram_token'] ?? null) && $c['telegram_token'] !== '') {
            try {
                Http::timeout(10)->post('https://api.telegram.org/bot'.$c['telegram_token'].'/sendMessage', ['chat_id' => $c['telegram_chat'], 'text' => $subject."\n".$text]);
            } catch (\Throwable) {
                logger()->warning('The alert could not be sent to Telegram.');
            }
        }
    }
}
