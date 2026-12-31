<?php

namespace App\Livewire;

use App\Models\Event;
use App\Models\EventPosition;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Lets a signed-in member request one or more positions on an event. Each
 * requested position is its own event_positions row, with its own time window
 * and notes, so staff can assign (or ignore) each one independently.
 */
class EventRegistration extends Component
{
    public Event $event;

    public $positions = [];

    public Collection $registrations;

    public $selectedPosition = '';

    public $start;

    public $end;

    public $notes;

    public function mount(Event $event)
    {
        $this->event = $event;
        $this->positions = $event->presetPositions ?? [];

        $this->resetForm();
        $this->loadRegistrations();
    }

    /**
     * Positions the member hasn't requested yet, for the "add" dropdown.
     */
    public function getAvailablePositionsProperty(): array
    {
        $requested = $this->registrations
            ->pluck('requested_position')
            ->map(fn ($position) => strtoupper($position))
            ->all();

        return array_values(array_filter(
            $this->positions,
            fn ($position) => ! in_array(strtoupper($position), $requested, true),
        ));
    }

    public function store()
    {
        $validated = $this->validate([
            'selectedPosition' => [
                'required',
                'string',
                Rule::in($this->positions),
                Rule::notIn($this->registrations->pluck('requested_position')->all()),
            ],
            'notes' => 'nullable|string|max:500',
            'start' => [
                'required',
                'date',
                'after_or_equal:'.$this->event->start->toDateTimeString(),
                'before_or_equal:'.$this->event->end->toDateTimeString(),
            ],
            'end' => [
                'required',
                'date',
                'after:start',
                'before_or_equal:'.$this->event->end->toDateTimeString(),
            ],
        ], [
            'selectedPosition.required' => 'Please select a position.',
            'selectedPosition.in' => 'Please select a position from the list.',
            'selectedPosition.not_in' => 'You have already requested this position.',
            'start.required' => 'Please select a start time.',
            'end.required' => 'Please select an end time.',
            'end.after' => 'The end time must be after the start time.',
            'start.before_or_equal' => 'The start time cannot be after the event ends.',
            'end.before_or_equal' => 'The end time cannot be after the event ends.',
        ]);

        $startTime = Carbon::parse($validated['start'], 'UTC');
        $endTime = Carbon::parse($validated['end'], 'UTC');

        if ($startTime->diffInMinutes($endTime) < 30) {
            $this->addError(
                'end',
                'Your registration must be at least 30 minutes long.'
            );

            return;
        }

        EventPosition::create([
            'user_id' => Auth::id(),
            'event_id' => $this->event->id,
            'requested_position' => $validated['selectedPosition'],
            'start' => $startTime,
            'end' => $endTime,
            'notes' => $validated['notes'],
        ]);

        $this->resetForm();
        $this->loadRegistrations();
    }

    /**
     * Withdraw one of the member's own requests on this event.
     */
    public function destroy(int $registrationId)
    {
        EventPosition::where('user_id', Auth::id())
            ->where('event_id', $this->event->id)
            ->whereNotNull('requested_position')
            ->findOrFail($registrationId)
            ->delete();

        $this->loadRegistrations();
    }

    /**
     * Only the member's own requests: a null requested_position is an
     * assignment staff added by hand, which isn't theirs to withdraw.
     */
    private function loadRegistrations(): void
    {
        $this->registrations = EventPosition::where('user_id', Auth::id())
            ->where('event_id', $this->event->id)
            ->whereNotNull('requested_position')
            ->orderBy('start')
            ->get();
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->selectedPosition = '';
        $this->notes = null;

        // Display event times as UTC
        $this->start = $this->event->start->utc()->format('Y-m-d\TH:i');
        $this->end = $this->event->end->utc()->format('Y-m-d\TH:i');
    }

    public function render()
    {
        return view('livewire.event-registration');
    }
}
