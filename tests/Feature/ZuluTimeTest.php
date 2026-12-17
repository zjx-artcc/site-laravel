<?php

use App\Enums\EventType;
use App\Livewire\EventsCalendar;
use App\Models\Event;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(PermissionSeeder::class));

function makeZuluTestEvent(): Event
{
    return Event::create([
        'title' => 'Zulu Event',
        'description' => 'desc',
        'start' => Carbon::create(2026, 4, 10, 18, 30, 0, 'UTC'),
        'end' => Carbon::create(2026, 4, 10, 21, 0, 0, 'UTC'),
        'type' => EventType::HOME,
        'featured_fields' => [],
        'hidden' => false,
    ]);
}

test('the zulu time component renders local time with zulu in brackets', function () {
    $this->blade('<x-zulu-time :time="$time"/>', ['time' => Carbon::create(2026, 4, 10, 18, 30, 0, 'UTC')])
        ->assertSee('Apr 10, 2026 14:30 EDT (1830z)')
        ->assertSee('datetime="2026-04-10T18:30:00Z"', false);
});

test('the zulu time component uses standard time in winter', function () {
    $this->blade('<x-zulu-time :time="$time"/>', ['time' => Carbon::create(2026, 12, 17, 15, 21, 0, 'UTC')])
        ->assertSee('Dec 17, 2026 10:21 EST (1521z)');
});

test('the zulu time component converts times from any zone', function () {
    $this->blade('<x-zulu-time :time="$time"/>', ['time' => Carbon::create(2026, 4, 10, 19, 30, 0, 'Europe/London')])
        ->assertSee('Apr 10, 2026 14:30 EDT (1830z)');
});

test('the zulu time component shows the local date when it differs from the zulu date', function () {
    $this->blade('<x-zulu-time :time="$time"/>', ['time' => Carbon::create(2026, 4, 11, 1, 0, 0, 'UTC')])
        ->assertSee('Apr 10, 2026 21:00 EDT (0100z)');
});

test('the zulu time component accepts a custom format and strings', function () {
    $this->blade('<x-zulu-time time="2026-04-10 07:05:00" format="H:i"/>')
        ->assertSee('03:05 EDT (0705z)')
        ->assertDontSee('Apr');
});

test('the zulu time component accepts another timezone', function () {
    $this->blade('<x-zulu-time :time="$time" timezone="America/Chicago"/>', ['time' => Carbon::create(2026, 4, 10, 18, 30, 0, 'UTC')])
        ->assertSee('Apr 10, 2026 13:30 CDT (1830z)');
});

test('the zulu time component renders nothing for a null time', function () {
    $this->blade('<x-zulu-time :time="null"/>')
        ->assertDontSee('<time', false);
});

test('the event page shows start and end in local and zulu time', function () {
    $event = makeZuluTestEvent();

    $this->actingAs(User::factory()->create())
        ->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('Apr 10, 2026 14:30 EDT (1830z)')
        ->assertSee('Apr 10, 2026 17:00 EDT (2100z)')
        ->assertDontSee('6:30 PM');
});

test('the events calendar shows times in local and zulu time', function () {
    makeZuluTestEvent();

    Livewire::test(EventsCalendar::class)
        ->set('currentYear', 2026)
        ->set('currentMonth', 4)
        ->assertSee('14:30 EDT (1830z)')
        ->assertSee('17:00 EDT (2100z)')
        ->assertDontSee('6:30 PM');
});
