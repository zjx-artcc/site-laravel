<?php

use App\Enums\EventType;
use App\Livewire\EventRegistrants;
use App\Models\Event;
use App\Models\EventPosition;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Mail::fake();
});

function limitEvent(array $attributes = []): Event
{
    return Event::create(array_merge([
        'title' => 'Assignment Limit Event',
        'description' => 'desc',
        'start' => now()->addDay()->startOfHour(),
        'end' => now()->addDay()->startOfHour()->addHours(3),
        'type' => EventType::HOME,
        'featured_fields' => [],
        'hidden' => false,
        'presetPositions' => ['MCO_TWR', 'MCO_APP', 'JAX_CTR'],
    ], $attributes));
}

function limitStaff(): User
{
    $staff = User::factory()->create();
    $staff->assignRole('staff', 'events');

    return $staff;
}

function limitRequest(Event $event, User $user, string $position, array $attributes = []): EventPosition
{
    return EventPosition::create(array_merge([
        'event_id' => $event->id,
        'user_id' => $user->id,
        'requested_position' => $position,
        'start' => $event->start,
        'end' => $event->end,
    ], $attributes));
}

function limitAssignment(Event $event, string $position): array
{
    return [
        'assigned_start' => $event->start->utc()->format('Y-m-d\TH:i'),
        'assigned_end' => $event->end->utc()->format('Y-m-d\TH:i'),
        'assigned_position' => $position,
    ];
}

test('new events do not allow multiple assignments per controller', function () {
    expect(limitEvent()->fresh()->allow_multiple_assignments)->toBeFalse();
});

test('a controller cannot be assigned two positions when the toggle is off', function () {
    $event = limitEvent();
    $member = User::factory()->create();
    $twr = limitRequest($event, $member, 'MCO_TWR');
    $app = limitRequest($event, $member, 'MCO_APP');

    $this->actingAs(limitStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$twr->id}", limitAssignment($event, 'MCO_TWR'))
        ->set("assignments.{$app->id}", limitAssignment($event, 'MCO_APP'))
        ->call('saveAll')
        ->assertDispatched('notify', type: 'error');

    expect($twr->fresh()->assigned_position)->toBeNull()
        ->and($app->fresh()->assigned_position)->toBeNull();
});

test('assigning a second position is refused when the controller already holds one', function () {
    $event = limitEvent();
    $member = User::factory()->create();
    $twr = limitRequest($event, $member, 'MCO_TWR', ['assigned_position' => 'MCO_TWR', 'position_status' => 'assigned']);
    $app = limitRequest($event, $member, 'MCO_APP');

    $this->actingAs(limitStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$app->id}", limitAssignment($event, 'MCO_APP'))
        ->call('saveAll')
        ->assertDispatched('notify', type: 'error');

    expect($twr->fresh()->assigned_position)->toBe('MCO_TWR')
        ->and($app->fresh()->assigned_position)->toBeNull();
});

test('the limit only blocks the over-assigned controller, not everyone else in the save', function () {
    $event = limitEvent();
    $greedy = User::factory()->create();
    $other = User::factory()->create();
    $greedyTwr = limitRequest($event, $greedy, 'MCO_TWR');
    $greedyApp = limitRequest($event, $greedy, 'MCO_APP');
    $otherCtr = limitRequest($event, $other, 'JAX_CTR');

    $this->actingAs(limitStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$greedyTwr->id}", limitAssignment($event, 'MCO_TWR'))
        ->set("assignments.{$greedyApp->id}", limitAssignment($event, 'MCO_APP'))
        ->set("assignments.{$otherCtr->id}", limitAssignment($event, 'JAX_CTR'))
        ->call('saveAll')
        ->assertDispatched('notify', type: 'error')
        ->assertDispatched('notify', type: 'success');

    expect($otherCtr->fresh()->assigned_position)->toBe('JAX_CTR')
        ->and($greedyTwr->fresh()->assigned_position)->toBeNull()
        ->and($greedyApp->fresh()->assigned_position)->toBeNull();
});

test('swapping a controller from one request to another in one save is allowed', function () {
    $event = limitEvent();
    $member = User::factory()->create();
    $twr = limitRequest($event, $member, 'MCO_TWR', ['assigned_position' => 'MCO_TWR', 'position_status' => 'assigned']);
    $app = limitRequest($event, $member, 'MCO_APP');

    $this->actingAs(limitStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$twr->id}.assigned_position", '')
        ->set("assignments.{$app->id}", limitAssignment($event, 'MCO_APP'))
        ->call('saveAll')
        ->assertNotDispatched('notify', type: 'error');

    expect($twr->fresh())
        ->assigned_position->toBeNull()
        ->position_status->toBe('pending')
        ->assigned_start->toBeNull();
    expect($app->fresh())
        ->assigned_position->toBe('MCO_APP')
        ->position_status->toBe('assigned');
});

test('a controller can be assigned several positions when the toggle is on', function () {
    $event = limitEvent(['allow_multiple_assignments' => true]);
    $member = User::factory()->create();
    $twr = limitRequest($event, $member, 'MCO_TWR');
    $app = limitRequest($event, $member, 'MCO_APP');

    $this->actingAs(limitStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$twr->id}", limitAssignment($event, 'MCO_TWR'))
        ->set("assignments.{$app->id}", limitAssignment($event, 'MCO_APP'))
        ->call('saveAll')
        ->assertNotDispatched('notify', type: 'error');

    expect($twr->fresh()->assigned_position)->toBe('MCO_TWR')
        ->and($app->fresh()->assigned_position)->toBe('MCO_APP');
});

test('unassigning while published sends no email', function () {
    $event = limitEvent(['published' => true]);
    $member = User::factory()->create();
    $twr = limitRequest($event, $member, 'MCO_TWR', [
        'assigned_position' => 'MCO_TWR',
        'position_status' => 'assigned',
        'notified_at' => now(),
    ]);

    $this->actingAs(limitStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$twr->id}.assigned_position", '')
        ->call('saveAll');

    Mail::assertNothingQueued();
    expect($twr->fresh()->assigned_position)->toBeNull()
        ->and($twr->fresh()->notified_at)->toBeNull();
});

test('choosing "No position" on a never-assigned row is not a change', function () {
    $event = limitEvent();
    $request = limitRequest($event, User::factory()->create(), 'MCO_TWR');

    $this->actingAs(limitStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$request->id}.assigned_position", '')
        ->call('saveAll')
        ->assertDispatched('notify', type: 'info');
});

test('events staff can toggle multiple assignments from the manage page', function () {
    $event = limitEvent();

    $this->actingAs(limitStaff())
        ->from(route('admin.events.manage', $event))
        ->patch(route('admin.event.multiple-assignments', $event))
        ->assertRedirect(route('admin.events.manage', $event));

    expect($event->fresh()->allow_multiple_assignments)->toBeTrue();

    $this->patch(route('admin.event.multiple-assignments', $event));

    expect($event->fresh()->allow_multiple_assignments)->toBeFalse();
});

test('members without manage events cannot toggle multiple assignments', function () {
    $event = limitEvent();

    $this->actingAs(User::factory()->create())
        ->patch(route('admin.event.multiple-assignments', $event))
        ->assertForbidden();

    expect($event->fresh()->allow_multiple_assignments)->toBeFalse();
});

test('the admin positions page can show Livewire notifications', function () {
    // Without a notify listener in the admin layout, a refused save looks
    // like a successful one: the dropdown keeps its value and nothing appears.
    $this->actingAs(limitStaff())
        ->get(route('admin.events.positions', limitEvent()))
        ->assertOk()
        ->assertSee('x-on:notify.window', false);
});

test('multiple assignments cannot be turned off while a controller holds several positions', function () {
    $event = limitEvent(['allow_multiple_assignments' => true]);
    $member = User::factory()->create(['first_name' => 'Web', 'last_name' => 'Ten']);
    limitRequest($event, $member, 'MCO_TWR', ['assigned_position' => 'MCO_TWR', 'position_status' => 'assigned']);
    $del = limitRequest($event, $member, 'MCO_APP', ['assigned_position' => 'MCO_APP', 'position_status' => 'assigned']);

    $this->actingAs(limitStaff())
        ->from(route('admin.events.manage', $event))
        ->patch(route('admin.event.multiple-assignments', $event))
        ->assertRedirect(route('admin.events.manage', $event))
        ->assertSessionHas('error', fn ($message) => str_contains($message, 'Web Ten (MCO_TWR, MCO_APP)'));

    expect($event->fresh()->allow_multiple_assignments)->toBeTrue();

    // Once the extra assignment is dropped, the switch turns off.
    $del->update(['assigned_position' => null, 'position_status' => 'pending']);

    $this->patch(route('admin.event.multiple-assignments', $event))
        ->assertSessionMissing('error');

    expect($event->fresh()->allow_multiple_assignments)->toBeFalse();
});

test('the refusal message is shown on the admin manage page', function () {
    $event = limitEvent(['allow_multiple_assignments' => true]);
    $member = User::factory()->create();
    limitRequest($event, $member, 'MCO_TWR', ['assigned_position' => 'MCO_TWR', 'position_status' => 'assigned']);
    limitRequest($event, $member, 'MCO_APP', ['assigned_position' => 'MCO_APP', 'position_status' => 'assigned']);

    $this->actingAs(limitStaff())
        ->from(route('admin.events.manage', $event))
        ->followingRedirects()
        ->patch(route('admin.event.multiple-assignments', $event))
        ->assertOk()
        ->assertSee('while controllers are assigned more than one position', false);
});
