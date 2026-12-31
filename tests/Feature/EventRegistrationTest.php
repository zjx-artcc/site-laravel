<?php

use App\Enums\EventType;
use App\Livewire\EventRegistration;
use App\Models\Event;
use App\Models\EventPosition;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

function registrationEvent(array $attributes = []): Event
{
    return Event::create(array_merge([
        'title' => 'Registration Test Event',
        'description' => 'desc',
        'start' => now()->addDay()->startOfHour(),
        'end' => now()->addDay()->startOfHour()->addHours(4),
        'type' => EventType::HOME,
        'featured_fields' => [],
        'hidden' => false,
        'positions_locked' => false,
        'presetPositions' => ['JAX_CTR', 'MCO_APP', 'MCO_TWR'],
    ], $attributes));
}

test('a member can request more than one position on the same event', function () {
    $member = User::factory()->create();
    $this->actingAs($member);
    $event = registrationEvent();

    $component = Livewire::test(EventRegistration::class, ['event' => $event])
        ->set('selectedPosition', 'JAX_CTR')
        ->set('notes', 'First choice')
        ->call('store')
        ->assertHasNoErrors()
        ->assertSet('selectedPosition', '')
        ->set('selectedPosition', 'MCO_APP')
        ->set('start', $event->start->copy()->addHours(2)->utc()->format('Y-m-d\TH:i'))
        ->call('store')
        ->assertHasNoErrors();

    $requests = EventPosition::where('user_id', $member->id)->where('event_id', $event->id)->orderBy('start')->get();

    expect($requests->pluck('requested_position')->all())->toBe(['JAX_CTR', 'MCO_APP'])
        ->and($requests[0]->notes)->toBe('First choice')
        ->and($requests[1]->notes)->toBeNull()
        ->and($requests[1]->start->equalTo($event->start->copy()->addHours(2)))->toBeTrue()
        ->and($requests->pluck('position_status')->unique()->all())->toBe(['pending']);

    expect($component->get('availablePositions'))->toBe(['MCO_TWR']);
});

test('a member cannot request the same position twice on one event', function () {
    $member = User::factory()->create();
    $this->actingAs($member);
    $event = registrationEvent();

    Livewire::test(EventRegistration::class, ['event' => $event])
        ->set('selectedPosition', 'JAX_CTR')
        ->call('store')
        ->assertHasNoErrors()
        ->set('selectedPosition', 'JAX_CTR')
        ->call('store')
        ->assertHasErrors(['selectedPosition' => 'not_in']);

    expect(EventPosition::where('user_id', $member->id)->count())->toBe(1);
});

test('a member cannot request a position that is not on the event', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(EventRegistration::class, ['event' => registrationEvent()])
        ->set('selectedPosition', 'ZJX_FAKE')
        ->call('store')
        ->assertHasErrors(['selectedPosition' => 'in']);

    expect(EventPosition::count())->toBe(0);
});

test('existing requests are loaded when the component mounts', function () {
    $member = User::factory()->create();
    $this->actingAs($member);
    $event = registrationEvent();

    foreach (['JAX_CTR', 'MCO_TWR'] as $position) {
        EventPosition::create([
            'event_id' => $event->id,
            'user_id' => $member->id,
            'requested_position' => $position,
            'start' => $event->start,
            'end' => $event->end,
        ]);
    }

    Livewire::test(EventRegistration::class, ['event' => $event])
        ->assertSet('registrations', fn ($registrations) => $registrations->count() === 2)
        ->assertSet('availablePositions', ['MCO_APP'])
        ->assertSee('JAX CTR')
        ->assertSee('MCO TWR')
        ->assertSee('2 requests submitted');
});

test('withdrawing removes only that request', function () {
    $member = User::factory()->create();
    $this->actingAs($member);
    $event = registrationEvent();

    $keep = EventPosition::create([
        'event_id' => $event->id,
        'user_id' => $member->id,
        'requested_position' => 'JAX_CTR',
        'start' => $event->start,
        'end' => $event->end,
    ]);
    $withdraw = EventPosition::create([
        'event_id' => $event->id,
        'user_id' => $member->id,
        'requested_position' => 'MCO_APP',
        'start' => $event->start,
        'end' => $event->end,
    ]);

    Livewire::test(EventRegistration::class, ['event' => $event])
        ->call('destroy', $withdraw->id)
        ->assertSet('availablePositions', ['MCO_APP', 'MCO_TWR']);

    expect(EventPosition::find($withdraw->id))->toBeNull()
        ->and(EventPosition::find($keep->id))->not->toBeNull();
});

test('a member cannot withdraw someone else\'s request', function () {
    $event = registrationEvent();
    $other = User::factory()->create();

    $foreign = EventPosition::create([
        'event_id' => $event->id,
        'user_id' => $other->id,
        'requested_position' => 'JAX_CTR',
        'start' => $event->start,
        'end' => $event->end,
    ]);

    $this->actingAs(User::factory()->create());

    // Over HTTP Livewire turns this into a 404; in tests the exception surfaces.
    expect(fn () => Livewire::test(EventRegistration::class, ['event' => $event])
        ->call('destroy', $foreign->id)
    )->toThrow(ModelNotFoundException::class);

    expect(EventPosition::find($foreign->id))->not->toBeNull();
});

test('requests shorter than 30 minutes are rejected', function () {
    $this->actingAs(User::factory()->create());
    $event = registrationEvent();

    Livewire::test(EventRegistration::class, ['event' => $event])
        ->set('selectedPosition', 'JAX_CTR')
        ->set('end', $event->start->copy()->addMinutes(15)->utc()->format('Y-m-d\TH:i'))
        ->call('store')
        ->assertHasErrors('end');

    expect(EventPosition::count())->toBe(0);
});

test('the manage page counts controllers, not requests', function () {
    $staff = User::factory()->create();
    $staff->assignRole('staff', 'events');
    $event = registrationEvent();
    $member = User::factory()->create();

    foreach (['JAX_CTR', 'MCO_APP', 'MCO_TWR'] as $position) {
        EventPosition::create([
            'event_id' => $event->id,
            'user_id' => $member->id,
            'requested_position' => $position,
            'start' => $event->start,
            'end' => $event->end,
        ]);
    }

    $this->actingAs($staff)
        ->get(route('admin.events.manage', $event))
        ->assertOk()
        ->assertViewHas('registrants', fn ($registrants) => $registrants->count() === 3)
        ->assertSeeInOrder(['Registered Controllers', '1', 'Most Requested Position']);
});
