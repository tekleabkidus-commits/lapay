<?php

declare(strict_types=1);

namespace App\Modules\Files;

use App\Kernel\Events\Alerts;
use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Virus check, the same choices as Na Live Support: a hosted scanner, clamd, or none for tests and demos. */
final class Scanner implements EventHandler
{
    public function handle(Event $event): void
    {
        $this->scan($event->resourceId);
    }

    public function scan(int $id): void
    {
        $f = T::find('files', $id);
        if ($f->status !== 'PENDING') {
            return;
        }
        T::q('files')->where('id', $id)->update(['scan_attempts' => $f->scan_attempts + 1]);
        $clean = $this->isClean((string) Files::disk()->get($f->object_key));
        T::q('files')->where('id', $id)->update(['status' => $clean ? 'AVAILABLE' : 'QUARANTINED', 'scanned_at' => DB::raw('now()')]);
        if (! $clean) {
            Alerts::raise('P2', 'infected_file', $f->public_ref, 'An uploaded file was dangerous and was locked away.', ['file' => $f->public_ref]);
        }
    }

    /** An error is thrown on, so the file stays locked and is tried again. */
    public function isClean(string $body): bool
    {
        return match (config('lalapay.media.scanner')) {
            'hosted' => $this->hosted($body), 'clamd' => $this->clamd($body), 'basic' => ! str_contains($body, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE'),
            default => throw new \RuntimeException('MEDIA_SCANNER must be hosted, clamd or basic.'),
        };
    }

    private function hosted(string $body): bool
    {
        $r = Http::withToken((string) config('lalapay.media.hosted.key'))->timeout(40)->withBody($body, 'application/octet-stream')->post((string) config('lalapay.media.hosted.url'))->throw();

        return match ($r->json('status')) {
            'clean' => true, 'infected' => false, default => throw new \RuntimeException('The scanner gave no clear answer.')
        };
    }

    private function clamd(string $body): bool
    {
        $c = config('lalapay.media.clamd');
        $s = @fsockopen($c['host'], $c['port'], $n, $m, 5) ?: throw new \RuntimeException('clamd does not answer.');
        stream_set_timeout($s, 40);
        fwrite($s, "zINSTREAM\0");
        foreach (str_split($body, 65536) as $part) {
            fwrite($s, pack('N', strlen($part)).$part);
        }
        fwrite($s, pack('N', 0));
        $answer = trim((string) stream_get_contents($s), "\0\n ");
        fclose($s);

        return str_ends_with($answer, 'OK') ? true : (str_contains($answer, 'FOUND') ? false : throw new \RuntimeException('clamd gave no clear answer.'));
    }
}
