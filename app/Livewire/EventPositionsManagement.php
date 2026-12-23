<?php

namespace App\Livewire;

use App\Models\Event;
use App\Models\EventPosition;
use App\Models\EventPositionPreset;
use Livewire\Component;

class EventPositionsManagement extends Component
{
    public Event $event;

    public array $positions = [];

    public string $newPosition = '';

    public array $presetNames = [];

    public string $selectedPreset = '';

    public bool $readOnly = false;

    /**
     * EventRegistrants sends this after changing assignments, so the lock on
     * each position stays in step with the table below it.
     */
    protected $listeners = ['event-roster-changed' => '$refresh'];

    public function mount(Event $event, bool $readOnly = false)
    {
        $this->event = $event;
        $this->readOnly = $readOnly;
        $this->positions = $event->presetPositions ?? [];
        $this->presetNames = EventPositionPreset::orderBy('name')->pluck('name')->all();
    }

    /**
     * Who is assigned to each position, keyed by uppercased position. Removing
     * any of these positions is blocked until it's unlocked.
     *
     * @return array<string, string>
     */
    public function getAssigneesProperty(): array
    {
        return EventPosition::with('user')
            ->where('event_id', $this->event->id)
            ->whereNotNull('assigned_position')
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($row) => strtoupper($row->assigned_position))
            ->map(fn ($rows) => $rows
                ->map(fn ($row) => $row->user ? "{$row->user->first_name} {$row->user->last_name}" : "user #{$row->user_id}")
                ->implode(', '))
            ->all();
    }

    /**
     * Unassign everyone from a position so it can be reassigned or removed.
     */
    public function unlockPosition(string $position)
    {
        abort_unless(auth()->user()?->can('assign event positions'), 403);

        $names = $this->assignees[strtoupper($position)] ?? null;

        if ($names === null) {
            $this->dispatch('notify', type: 'info', message: "{$position} is already unlocked.");

            return;
        }

        EventPosition::where('event_id', $this->event->id)
            ->whereNotNull('assigned_position')
            ->get()
            ->filter(fn ($row) => strtoupper($row->assigned_position) === strtoupper($position))
            ->each(fn ($row) => $row->unassign());

        unset($this->assignees);

        $this->dispatch('event-roster-changed')->to(EventRegistrants::class);
        $this->dispatch('notify', type: 'success', message: "{$position} unlocked. Unassigned: {$names}.");
    }

    public function addPosition()
    {
        abort_unless(auth()->user()?->can('assign event positions'), 403);

        $position = strtoupper(trim($this->newPosition));
        $this->newPosition = '';

        if ($position === '' || $this->hasPosition($position)) {
            return;
        }

        $this->positions[] = $position;

        // Adding can never remove an assigned position, so it's safe to persist
        // immediately instead of waiting on a separate Save click.
        $this->save();
    }

    public function removePosition(string $position)
    {
        abort_unless(auth()->user()?->can('assign event positions'), 403);

        if (isset($this->assignees[strtoupper($position)])) {
            $this->dispatch('notify', type: 'error', message: "Can't remove {$position} — a controller is already assigned to it. Unlock it first.");

            return;
        }

        $this->positions = collect($this->positions)
            ->reject(fn ($p) => strtoupper($p) === strtoupper($position))
            ->values()
            ->all();

        $this->save();
    }

    public function loadPreset()
    {
        abort_unless(auth()->user()?->can('assign event positions'), 403);

        if ($this->selectedPreset === '') {
            return;
        }

        $preset = EventPositionPreset::where('name', $this->selectedPreset)->first();

        abort_if($preset === null, 404);

        $this->positions = collect($preset->positions ?? [])
            ->map(fn ($p) => strtoupper(trim($p)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $this->selectedPreset = '';

        $this->save();
    }

    public function save()
    {
        // Livewire's update endpoint does not inherit the mounting page's route
        // middleware, so mutators have to re-check the permission themselves.
        abort_unless(auth()->user()?->hasPermissionTo('assign event positions'), 403);

        $newPositions = collect($this->positions)
            ->map(fn ($position) => strtoupper(trim($position)))
            ->filter()
            ->unique()
            ->values();

        $blockedPositions = EventPosition::assignedPositionsOutsideOf($this->event->id, $newPositions->all());

        if ($blockedPositions->isNotEmpty()) {
            $this->positions = $this->event->fresh()->presetPositions ?? [];

            $this->dispatch('notify', type: 'error', message: 'Cannot remove assigned position(s): '.$blockedPositions->implode(', '));

            return;
        }

        $positions = $newPositions->all();

        $this->event->update(['presetPositions' => $positions]);

        $this->positions = $positions;

        $this->dispatch('event-roster-changed')->to(EventRegistrants::class);
        $this->dispatch('notify', type: 'success', message: 'Positions updated.');
    }

    private function hasPosition(string $position): bool
    {
        return collect($this->positions)->contains(fn ($p) => strtoupper($p) === strtoupper($position));
    }
}
