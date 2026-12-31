<?php

use App\Jobs\SyncVatsimMemberSessions;
use App\Jobs\SyncVatsimSessions;
use App\Models\ControllerMonthlyStat;
use App\Models\ControllerSession;
use App\Models\StatisticsPrefixes;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config()->set('app.vatsim_api_url', 'https://api.vatsim.net');
    config()->set('app.vatsim_stats_sync_rate_limit', 3);
});

test('the monthly VATSIM sync queues one member job for each rostered controller', function () {
    $first = User::factory()->create(['rostered' => true]);
    $second = User::factory()->create(['rostered' => true]);
    User::factory()->create(['rostered' => false]);

    Queue::fake();

    (new SyncVatsimSessions('2026-08-01', '2026-08-31'))->handle();

    Queue::assertPushed(SyncVatsimMemberSessions::class, 2);
    Queue::assertPushed(SyncVatsimMemberSessions::class, fn (SyncVatsimMemberSessions $job) => $job->userId === $first->id && $job->year === 2026 && $job->month === 8);
    Queue::assertPushed(SyncVatsimMemberSessions::class, fn (SyncVatsimMemberSessions $job) => $job->userId === $second->id && $job->year === 2026 && $job->month === 8);
});

test('date ranges queue every touched month across a year boundary with staggered delays', function () {
    $user = User::factory()->create(['rostered' => true]);
    Queue::fake();
    $this->travelTo(now()->startOfSecond());

    (new SyncVatsimSessions('2025-12-31T23:59:59Z', '2026-02-01T00:00:00Z'))->handle();

    $jobs = Queue::pushed(SyncVatsimMemberSessions::class);
    expect($jobs->map(fn ($job) => [$job->userId, $job->year, $job->month])->all())->toBe([
        [$user->id, 2025, 12],
        [$user->id, 2026, 1],
        [$user->id, 2026, 2],
    ]);
    expect($jobs->map(fn ($job) => (int) now()->diffInSeconds($job->delay))->all())->toBe([0, 20, 40]);
});

test('the member VATSIM sync reduces the final page limit to the remaining record count', function () {
    $user = User::factory()->create(['id' => 1234567, 'rostered' => true]);
    StatisticsPrefixes::create(['name' => 'JAX']);
    $pages = [];

    Queue::fake();

    Http::fake(function (Request $request) use (&$pages, $user) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $pages[] = ['limit' => (int) $query['limit'], 'offset' => (int) $query['offset']];

        $offset = (int) $query['offset'];
        $limit = (int) $query['limit'];
        $items = array_map(fn (int $id) => [
            'connection_id' => [
                'id' => $id,
                'vatsim_id' => (string) $user->id,
                'callsign' => "JAX_{$id}_APP",
                'start' => '2026-08-15T00:00:00+00:00',
                'end' => '2026-08-15T01:00:00+00:00',
            ],
        ], range($offset + 1, min($offset + $limit, 101)));

        return Http::response(['items' => $items, 'count' => 101]);
    });

    (new SyncVatsimMemberSessions($user->id, 2026, 8))->handle();

    Queue::assertPushed(
        SyncVatsimMemberSessions::class,
        fn (SyncVatsimMemberSessions $job) => $job->userId === $user->id && $job->offset === 100 && $job->total === 101,
    );
    expect(ControllerMonthlyStat::count())->toBe(0);

    (new SyncVatsimMemberSessions($user->id, 2026, 8, 100, 101))->handle();

    expect($pages)->toBe([
        ['limit' => 100, 'offset' => 0],
        ['limit' => 1, 'offset' => 100],
    ]);
    expect(ControllerSession::count())->toBe(101);

    $stat = ControllerMonthlyStat::sole();
    expect($stat->approach_hours)->toBe(101.0)
        ->and($stat->totalHours())->toBe(101.0);
});

test('the member VATSIM sync uses the shared per-environment page rate limit', function () {
    $job = new SyncVatsimMemberSessions(1234567, 2026, 8);
    $limiter = app(RateLimiter::class)->limiter('vatsim-atc-sessions');
    $limit = $limiter($job);

    expect($job->middleware())->toHaveCount(1)
        ->and($limit->maxAttempts)->toBe(3)
        ->and($limit->decaySeconds)->toBe(60);
});

test('the member VATSIM sync stops after the page that reaches before the requested month', function () {
    $user = User::factory()->create(['id' => 1234569, 'rostered' => true]);
    StatisticsPrefixes::create(['name' => 'JAX']);

    Queue::fake();
    Http::fake([
        "https://api.vatsim.net/v2/members/{$user->id}/atc*" => Http::response([
            'count' => 200,
            'items' => [
                ['connection_id' => [
                    'id' => 1,
                    'vatsim_id' => (string) $user->id,
                    'callsign' => 'JAX_1_APP',
                    'start' => '2026-08-15T00:00:00+00:00',
                    'end' => '2026-08-15T01:00:00+00:00',
                ]],
                ['connection_id' => [
                    'id' => 2,
                    'vatsim_id' => (string) $user->id,
                    'callsign' => 'JAX_2_APP',
                    'start' => '2026-07-31T23:00:00+00:00',
                    'end' => '2026-08-01T00:00:00+00:00',
                ]],
            ],
        ]),
    ]);

    (new SyncVatsimMemberSessions($user->id, 2026, 8))->handle();

    Queue::assertNothingPushed();
    expect(ControllerSession::orderBy('id')->pluck('id')->all())->toBe([1, 2]);
    expect(ControllerMonthlyStat::sole()->approach_hours)->toBe(1.0);
});

test('the member VATSIM sync stores all sessions with a statistics prefix but totals only the requested month', function () {
    $user = User::factory()->create(['id' => 1234568, 'rostered' => true]);
    StatisticsPrefixes::create(['name' => 'JAX']);

    Http::fake([
        "https://api.vatsim.net/v2/members/{$user->id}/atc*" => Http::response([
            'count' => 3,
            'items' => [
                ['connection_id' => [
                    'id' => 1,
                    'vatsim_id' => (string) $user->id,
                    'callsign' => 'JAX_1_APP',
                    'start' => '2026-08-15T00:00:00+00:00',
                    'end' => '2026-08-15T01:00:00+00:00',
                ]],
                ['connection_id' => [
                    'id' => 2,
                    'vatsim_id' => (string) $user->id,
                    'callsign' => 'ZMA_1_APP',
                    'start' => '2026-08-15T00:00:00+00:00',
                    'end' => '2026-08-15T01:00:00+00:00',
                ]],
                ['connection_id' => [
                    'id' => 3,
                    'vatsim_id' => (string) $user->id,
                    'callsign' => 'JAX_2_APP',
                    'start' => '2026-09-01T00:00:00+00:00',
                    'end' => '2026-09-01T01:00:00+00:00',
                ]],
            ],
        ]),
    ]);

    (new SyncVatsimMemberSessions($user->id, 2026, 8))->handle();

    expect(ControllerSession::pluck('id')->all())->toBe([1, 3]);
    expect(ControllerMonthlyStat::sole()->approach_hours)->toBe(1.0);
});

test('statistics writers can queue a Core API sync from the admin form', function () {
    Queue::fake();

    $user = User::factory()->create();
    $user->assignRole(['staff', 'facilities']);

    $this->actingAs($user)
        ->get(route('admin.index'))
        ->assertOk()
        ->assertSee('Sync VATSIM Core Statistics')
        ->assertSee('name="from_date"', false)
        ->assertSee('name="to_date"', false);

    $this->actingAs($user)
        ->post(route('statistics.sync'), [
            'from_date' => '2026-01-01',
            'to_date' => '2026-01-31',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    Queue::assertPushed(SyncVatsimSessions::class, function (SyncVatsimSessions $job) {
        return $job->from === '2026-01-01T00:00:00+00:00'
            && $job->to === '2026-01-31T23:59:59+00:00';
    });
});

test('the statistics sync command queues the first Core API page', function () {
    Queue::fake();

    $this->artisan('statistics:sync', [
        'from' => '2026-01-01',
        'to' => '2026-01-31',
    ])
        ->expectsOutput('Queued VATSIM Core statistics sync from 2026-01-01T00:00:00+00:00 to 2026-01-31T00:00:00+00:00.')
        ->assertSuccessful();

    Queue::assertPushed(SyncVatsimSessions::class, function (SyncVatsimSessions $job) {
        return $job->from === '2026-01-01T00:00:00+00:00'
            && $job->to === '2026-01-31T00:00:00+00:00';
    });
});

test('statistics sync requires a valid date range', function () {
    $user = User::factory()->create();
    $user->assignRole(['staff', 'facilities']);

    $this->actingAs($user)
        ->from(route('admin.index'))
        ->post(route('statistics.sync'), [
            'from_date' => '2026-02-01',
            'to_date' => '2026-01-31',
        ])
        ->assertRedirect(route('admin.index'))
        ->assertSessionHasErrors('from_date');
});
