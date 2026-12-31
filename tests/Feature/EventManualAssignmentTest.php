<?php

use App\Enums\EventType;
use App\Livewire\EventPositionsManagement;
use App\Livewire\EventRegistrants;
use App\Livewire\EventRegistration;
use App\Mail\EventPositionAssigned;
use App\Models\Event;
use App\Models\EventPosition;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Mail::fake();
});

function manualEvent(array $attributes = []): Event
{
    return Event::create(array_merge([
        'title' => 'Manual Assignment Event',
        'description' => 'desc',
        'start' => now()->addDay()->startOfHour(),
        'end' => now()->addDay()->startOfHour()->addHours(3),
        'type' => EventType::HOME,
        'featured_fields' => [],
        'hidden' => false,
        'presetPositions' => ['MCO_TWR', 'MCO_APP'],
    ], $attributes));
}

function manualStaff(): User
{
    $staff = User::factory()->create();
    $staff->assignRole('staff', 'events');

    return $staff;
}

function manualRow(Event $event, User $user, ?string $requested, ?string $assigned = null): EventPosition
{
    return EventPosition::create([
        'event_id' => $event->id,
        'user_id' => $user->id,
        'requested_position' => $requested,
        'assigned_position' => $assigned,
        'position_status' => $assigned ? 'assigned' : 'pending',
        'start' => $event->start,
        'end' => $event->end,
    ]);
}

test('staff can assign a controller who never requested a position', function () {
    $event = manualEvent();
    $member = User::factory()->create();
    $this->actingAs(manualStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->call('selectController', $member->id)
        ->set('manualPosition', 'MCO_TWR')
        ->call('assignController')
        ->assertHasNoErrors()
        ->assertDispatched('notify', type: 'success')
        ->assertDispatchedTo(EventPositionsManagement::class, 'event-roster-changed')
        ->assertSet('manualUserId', null)
        ->assertSee('Added by staff');

    $row = EventPosition::sole();

    expect($row->user_id)->toBe($member->id)
        ->and($row->requested_position)->toBeNull()
        ->and($row->assigned_position)->toBe('MCO_TWR')
        ->and($row->position_status)->toBe('assigned')
        ->and($row->assigned_start->equalTo($event->start))->toBeTrue()
        ->and($row->assigned_end->equalTo($event->end))->toBeTrue()
        ->and($row->notified_at)->toBeNull();
    Mail::assertNothingQueued();
});

test('assigning a controller to a position they requested uses their request', function () {
    $event = manualEvent();
    $member = User::factory()->create();
    $request = manualRow($event, $member, 'MCO_TWR');
    $this->actingAs(manualStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set('manualUserId', $member->id)
        ->set('manualPosition', 'MCO_TWR')
        ->call('assignController');

    expect(EventPosition::count())->toBe(1)
        ->and($request->fresh()->assigned_position)->toBe('MCO_TWR');
});

test('manual assignment emails the controller when the event is published', function () {
    $event = manualEvent(['published' => true]);
    $member = User::factory()->create();
    $this->actingAs(manualStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set('manualUserId', $member->id)
        ->set('manualPosition', 'MCO_TWR')
        ->call('assignController');

    Mail::assertQueued(EventPositionAssigned::class, fn ($mail) => $mail->hasTo($member->email) && ! $mail->isUpdate);
    expect(EventPosition::sole()->notified_at)->not->toBeNull();
});

test('manual assignment follows the one position per controller limit', function () {
    $event = manualEvent();
    $member = User::factory()->create();
    manualRow($event, $member, 'MCO_APP', 'MCO_APP');
    $this->actingAs(manualStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set('manualUserId', $member->id)
        ->set('manualPosition', 'MCO_TWR')
        ->call('assignController')
        ->assertDispatched('notify', type: 'error');

    expect(EventPosition::count())->toBe(1);

    $event->update(['allow_multiple_assignments' => true]);

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set('manualUserId', $member->id)
        ->set('manualPosition', 'MCO_TWR')
        ->call('assignController')
        ->assertNotDispatched('notify', type: 'error');

    expect(EventPosition::count())->toBe(2);
});

test('a controller cannot be assigned the same position twice', function () {
    $event = manualEvent(['allow_multiple_assignments' => true]);
    $member = User::factory()->create();
    manualRow($event, $member, null, 'MCO_TWR');
    $this->actingAs(manualStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set('manualUserId', $member->id)
        ->set('manualPosition', 'MCO_TWR')
        ->call('assignController')
        ->assertDispatched('notify', type: 'error');

    expect(EventPosition::count())->toBe(1);
});

test('saving counts a manual assignment added since the page loaded', function () {
    $event = manualEvent();
    $member = User::factory()->create();
    $request = manualRow($event, $member, 'MCO_APP');
    $this->actingAs(manualStaff());

    $component = Livewire::test(EventRegistrants::class, ['event' => $event]);
    manualRow($event, $member, null, 'MCO_TWR');

    $component->set("assignments.{$request->id}.assigned_position", 'MCO_APP')
        ->call('saveAll')
        ->assertDispatched('notify', type: 'error');

    expect($request->fresh()->assigned_position)->toBeNull();
});

test('manual assignment validates the controller, position and times', function () {
    $event = manualEvent();
    $unrostered = User::factory()->create(['rostered' => false]);
    $this->actingAs(manualStaff());

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->call('assignController')
        ->assertHasErrors(['manualUserId' => 'required', 'manualPosition' => 'required'])
        ->set('manualUserId', $unrostered->id)
        ->set('manualPosition', 'JAX_CTR')
        ->set('manualEnd', $event->start->copy()->subHour()->format('Y-m-d\TH:i'))
        ->call('assignController')
        ->assertHasErrors(['manualUserId', 'manualPosition', 'manualEnd']);

    expect(EventPosition::count())->toBe(0);
});

test('the controller search finds rostered controllers by name or CID', function () {
    $match = User::factory()->create(['id' => 1234567, 'first_name' => 'Zebulon', 'last_name' => 'Quist']);
    User::factory()->create(['first_name' => 'Zebulon', 'last_name' => 'Gone', 'rostered' => false]);
    $this->actingAs(manualStaff());

    $component = Livewire::test(EventRegistrants::class, ['event' => manualEvent()]);

    foreach (['zebulon q', '12345'] as $term) {
        $component->set('controllerSearch', $term)
            ->assertSet('controllerResults', fn ($results) => $results->contains($match));
    }

    $component->set('controllerSearch', 'zebulon')
        ->assertSee('Zebulon Quist')
        ->assertDontSee('Zebulon Gone');
});

test('members without assign event positions cannot assign or unlock', function () {
    $event = manualEvent();
    $member = User::factory()->create();
    $row = manualRow($event, $member, 'MCO_TWR', 'MCO_TWR');

    $viewer = User::factory()->create();
    $viewer->assignRole('staff');
    $viewer->givePermissionTo('manage events');
    $this->actingAs($viewer);

    Livewire::test(EventRegistrants::class, ['event' => $event])
        ->assertDontSee('Assign a Controller')
        ->call('assignController')
        ->assertForbidden();

    Livewire::test(EventPositionsManagement::class, ['event' => $event, 'readOnly' => true])
        ->call('unlockPosition', 'MCO_TWR')
        ->assertForbidden();

    expect($row->fresh()->assigned_position)->toBe('MCO_TWR');
});

test('unlocking a position unassigns everyone on it and lets it be removed', function () {
    $event = manualEvent(['published' => true]);
    $requested = manualRow($event, User::factory()->create(), 'MCO_TWR', 'MCO_TWR');
    $added = manualRow($event, User::factory()->create(), null, 'mco_twr');
    $other = manualRow($event, User::factory()->create(), 'MCO_APP', 'MCO_APP');
    $this->actingAs(manualStaff());

    Livewire::test(EventPositionsManagement::class, ['event' => $event])
        ->call('unlockPosition', 'MCO_TWR')
        ->assertDispatched('notify', type: 'success')
        ->assertDispatchedTo(EventRegistrants::class, 'event-roster-changed')
        ->call('removePosition', 'MCO_TWR')
        ->assertSet('positions', ['MCO_APP']);

    // The member's request survives; the row staff added has nothing behind it.
    expect($requested->fresh())
        ->assigned_position->toBeNull()
        ->position_status->toBe('pending');
    expect($added->fresh())->toBeNull()
        ->and($other->fresh()->assigned_position)->toBe('MCO_APP');
    Mail::assertNothingQueued();
});

test('refreshing the table keeps unsaved edits but not on an unlocked row', function () {
    $event = manualEvent();
    $unlocked = manualRow($event, User::factory()->create(), 'MCO_TWR', 'MCO_TWR');
    $edited = manualRow($event, User::factory()->create(), 'MCO_APP');
    $this->actingAs(manualStaff());

    $component = Livewire::test(EventRegistrants::class, ['event' => $event])
        ->set("assignments.{$unlocked->id}.assigned_end", $event->end->copy()->subHour()->format('Y-m-d\TH:i'))
        ->set("assignments.{$edited->id}.assigned_position", 'MCO_APP');

    $unlocked->fresh()->unassign();

    $component->dispatch('event-roster-changed')
        ->assertSet("assignments.{$unlocked->id}.assigned_position", null)
        ->assertSet("assignments.{$edited->id}.assigned_position", 'MCO_APP');
});

test('a manual assignment is not listed as a request the member can withdraw', function () {
    $event = manualEvent();
    $member = User::factory()->create();
    $row = manualRow($event, $member, null, 'MCO_TWR');
    $this->actingAs($member);

    $component = Livewire::test(EventRegistration::class, ['event' => $event])
        ->assertCount('registrations', 0);

    expect(fn () => $component->call('destroy', $row->id))->toThrow(ModelNotFoundException::class);
    expect($row->fresh())->not->toBeNull();
});

test('a manual assignment shows on the member profile only once published', function () {
    $event = manualEvent();
    $member = User::factory()->create();
    manualRow($event, $member, null, 'MCO_TWR');
    $this->actingAs($member);

    $this->get(route('users.show.registered-events', $member))
        ->assertOk()
        ->assertDontSee('Manual Assignment Event');

    $event->update(['published' => true]);

    $this->get(route('users.show.registered-events', $member))
        ->assertOk()
        ->assertSee('Manual Assignment Event')
        ->assertSee('Assigned by staff');
});
