<?php

declare(strict_types=1);

use App\Modules\Demo\DemoTraffic;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Finder\Finder;

it('puts one pretend payment in the queue, and that job does not start another one', function (): void {
    config(['lalapay.demo' => true]);
    Queue::fake();
    require base_path('routes/console.php');
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => $e->description === 'demo');
    expect($event)->not->toBeNull();
    DB::beginTransaction(); // other tests count the clock's rows
    $event->run(app());
    DB::rollBack();
    Queue::assertPushedOn('background', DemoTraffic::class);
    Queue::assertPushed(DemoTraffic::class, 1);
    Queue::assertNotPushed(CallQueuedClosure::class);
    (new DemoTraffic)->handle();
    Queue::assertPushed(DemoTraffic::class, 1);
});

it('never queues a closure', function (): void {
    foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('routes')]) as $f) {
        expect(preg_match('/\bdispatch\(\s*(static\s+)?(fn|function)\b/', $f->getContents()))->toBe(0, $f->getRelativePathname());
    }
});
