<?php

namespace App\Livewire;

use App\Mail\EventPositionAssigned;
use App\Models\Event;
use App\Models\EventPosition;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Component;

class EventRegistrants extends Component
{
    public Collection $registrants;

    public Event $event;

    public array $positions = [];

    public array $assignments = [];

    /**
     * A snapshot of $assignments as loaded from the DB, so saveAll() can tell
     * which rows the admin actually touched without relying on Eloquent's
     * isDirty() — which would be true for every row once assigned_start/end
     * fall back to the event's own start/end (see mount()), even ones nobody
     * edited. Must be public: Livewire only persists public properties across
     * requests, and this needs to survive from mount() to saveAll().
     */
    public array $originalAssignments = [];

    public bool $publishedPositions = false;

    // The "Assign a Controller" form, for controllers who didn't request the
    // position themselves.
    public string $controllerSearch = '';

    public ?int $manualUserId = null;

    public string $manualPosition = '';

    public string $manualStart = '';

    public string $manualEnd = '';

    public function mount(Event $event)
    {
        $this->event = $event;
        $this->publishedPositions = (bool) $this->event->published;

        $this->loadRegistrants();
        $this->resetManualForm();
    }

    private function loadRegistrants(): void
    {
        // A member can request several positions, one row each; keep a
        // member's rows next to each other so staff see their options together.
        $this->registrants = EventPosition::with('user')
            ->where('event_id', $this->event->id)
            ->orderBy('user_id')
            ->orderBy('start')
            ->orderBy('id')
            ->get();
        $this->positions = $this->event->presetPositions ?? [];
        $this->assignments = [];

        foreach ($this->registrants as $registrant) {
            $this->assignments[$registrant->id] = [
                'assigned_start' => ($registrant->assigned_start ?? $registrant->start)->utc()->format('Y-m-d\TH:i'),
                'assigned_end' => ($registrant->assigned_end ?? $registrant->end)->utc()->format('Y-m-d\TH:i'),
                'assigned_position' => $registrant->assigned_position,
            ];
        }

        $this->originalAssignments = $this->assignments;
    }

    /**
     * Reload the table after assignments or the position list changed, keeping
     * edits staff haven't saved yet. An edit is dropped if that row's position
     * changed in the database, so saving can't quietly undo an unlock.
     */
    #[On('event-roster-changed')]
    public function refreshRegistrants(): void
    {
        $unsaved = array_filter(
            $this->assignments,
            fn ($id) => $this->rowChanged($id),
            ARRAY_FILTER_USE_KEY,
        );
        $previous = $this->originalAssignments;

        $this->event->refresh();
        $this->loadRegistrants();

        foreach ($unsaved as $id => $data) {
            if (isset($this->originalAssignments[$id])
                && $this->normalizeAssignment($this->originalAssignments[$id])['assigned_position']
                    === $this->normalizeAssignment($previous[$id] ?? [])['assigned_position']) {
                $this->assignments[$id] = $data;
            }
        }
    }

    /**
     * Livewire's update endpoint does not inherit the mounting page's route
     * middleware, so every mutator below has to re-check its permission itself.
     */
    private function authorizePermission(string $permission): void
    {
        abort_unless(auth()->user()?->hasPermissionTo($permission), 403);
    }

    public function getCanAssignProperty(): bool
    {
        return (bool) auth()->user()?->can('assign event positions');
    }

    /**
     * Rostered controllers matching the search box, by name or CID.
     */
    public function getControllerResultsProperty(): Collection
    {
        $term = mb_strtolower(trim($this->controllerSearch));

        if (! $this->canAssign || mb_strlen($term) < 2) {
            return new Collection;
        }

        return User::where('rostered', true)
            ->where(fn ($query) => $query
                ->whereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", ["%{$term}%"])
                ->orWhereRaw('CAST(id AS TEXT) LIKE ?', ["{$term}%"]))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(8)
            ->get();
    }

    public function getSelectedControllerProperty(): ?User
    {
        if (! $this->canAssign || $this->manualUserId === null) {
            return null;
        }

        return User::where('rostered', true)->find($this->manualUserId);
    }

    public function selectController(int $userId): void
    {
        $this->authorizePermission('assign event positions');

        $this->manualUserId = $userId;
        $this->controllerSearch = '';
        $this->resetValidation('manualUserId');
    }

    public function clearController(): void
    {
        $this->manualUserId = null;
    }

    /**
     * Assign a controller to a position straight away, whether or not they
     * requested it. If they did, their request is used; otherwise a row with
     * no requested_position is created.
     */
    public function assignController()
    {
        $this->authorizePermission('assign event positions');

        $this->event->refresh();

        $this->validate([
            'manualUserId' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('rostered', true)),
            ],
            'manualPosition' => ['required', 'string', Rule::in($this->event->presetPositions ?? [])],
            'manualStart' => ['required', 'date'],
            'manualEnd' => ['required', 'date', 'after:manualStart'],
        ], [
            'manualUserId.required' => 'Please choose a controller.',
            'manualUserId.exists' => 'That controller is not on the roster.',
            'manualPosition.required' => 'Please choose a position.',
            'manualPosition.in' => 'That position is not on this event.',
            'manualStart.required' => 'Please enter a start time.',
            'manualEnd.required' => 'Please enter an end time.',
            'manualEnd.after' => 'The end time must be after the start time.',
        ]);

        $user = User::findOrFail($this->manualUserId);
        $name = "{$user->first_name} {$user->last_name}";
        $position = $this->manualPosition;

        $rows = EventPosition::where('event_id', $this->event->id)
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();
        $held = $rows->pluck('assigned_position')->filter();

        if ($held->contains(fn ($p) => strtoupper($p) === strtoupper($position))) {
            $this->dispatch('notify', type: 'error', message: "{$name} is already assigned to {$position}.");

            return;
        }

        if ($held->isNotEmpty() && ! $this->event->allow_multiple_assignments) {
            $this->dispatch('notify', type: 'error', message: "{$name} is already assigned to {$held->implode(', ')} and can only be assigned one position on this event. Unlock that position first, or turn on \"Allow Multiple Positions Per Controller\" on the Manage tab.");

            return;
        }

        $registrant = $rows->first(fn ($row) => $row->assigned_position === null
            && strtoupper((string) $row->requested_position) === strtoupper($position))
            ?? new EventPosition([
                'event_id' => $this->event->id,
                'user_id' => $user->id,
                'start' => $this->manualStart,
                'end' => $this->manualEnd,
            ]);

        $this->assign($registrant, [
            'assigned_start' => $this->manualStart,
            'assigned_end' => $this->manualEnd,
            'assigned_position' => $position,
        ], isUpdate: false);

        $this->resetManualForm();
        $this->rosterChanged();

        $this->dispatch('notify', type: 'success', message: "{$name} assigned to {$position}.");
    }

    private function resetManualForm(): void
    {
        $this->controllerSearch = '';
        $this->manualUserId = null;
        $this->manualPosition = '';
        $this->manualStart = $this->event->start->utc()->format('Y-m-d\TH:i');
        $this->manualEnd = $this->event->end->utc()->format('Y-m-d\TH:i');
    }

    /**
     * Reload this table and tell the position list above it to update its locks.
     */
    private function rosterChanged(): void
    {
        $this->refreshRegistrants();
        $this->dispatch('event-roster-changed')->to(EventPositionsManagement::class);
    }

    public function publishPositions()
    {
        $this->authorizePermission('publish events');

        $this->event->published = true;
        $this->event->save();

        $this->publishedPositions = $this->event->published;

        // Notify every assigned registrant who hasn't been told about their
        // current assignment yet — never everyone again on a repeat publish.
        $toNotify = EventPosition::with('user')
            ->where('event_id', $this->event->id)
            ->whereNotNull('assigned_position')
            ->whereNull('notified_at')
            ->get();

        foreach ($toNotify as $registrant) {
            $registrant->notified_at = now();
            $registrant->save();

            Mail::to($registrant->user->email)->queue(new EventPositionAssigned($registrant));
        }

        $this->dispatch('notify', type: 'success', message: 'Positions published.');
    }

    public function unpublishPositions()
    {
        $this->authorizePermission('publish events');

        $this->event->published = false;
        $this->event->save();
        $this->publishedPositions = $this->event->published;

        $this->dispatch('notify', type: 'warning', message: 'Positions unpublished.');
    }

    /**
     * Persist every registrant's assignment in one action, skipping rows
     * nobody has touched (never assigned in the DB, still blank on the form).
     */
    public function saveAll()
    {
        $this->authorizePermission('assign event positions');

        // Livewire component state can persist across requests within the same
        // page session, so re-check the current published value from the DB.
        $this->event->refresh();

        $errors = [];
        $savedCount = 0;

        $blockedUserIds = $this->event->allow_multiple_assignments
            ? []
            : $this->usersOverAssignmentLimit();

        foreach ($blockedUserIds as $userId) {
            $user = $this->registrants->firstWhere('user_id', $userId)?->user;
            $name = $user ? "{$user->first_name} {$user->last_name}" : "user #{$userId}";

            $errors[] = "{$name} can only be assigned one position on this event. Set their other requests to \"No position\", or turn on \"Allow Multiple Positions Per Controller\" on the Manage tab.";
        }

        foreach ($this->registrants as $registrant) {
            // Unassigning is always allowed: it's how staff get a blocked
            // controller back under the limit.
            if (in_array($registrant->user_id, $blockedUserIds, true)
                && filled($this->assignments[$registrant->id]['assigned_position'] ?? null)) {
                continue;
            }

            $result = $this->persistAssignment($registrant->id);

            if ($result === true) {
                $savedCount++;
            } elseif (is_string($result)) {
                $errors[] = $result;
            }
        }

        if (! empty($errors)) {
            $this->dispatch('notify', type: 'error', message: implode(' ', $errors));
        }

        if ($savedCount > 0) {
            $this->rosterChanged();

            $this->dispatch('notify', type: 'success', message: $savedCount === 1
                ? 'Saved 1 position assignment.'
                : "Saved {$savedCount} position assignments.");
        } elseif (empty($errors)) {
            $this->dispatch('notify', type: 'info', message: 'No changes to save.');
        }
    }

    /**
     * Users who would end up assigned to more than one position on this event
     * if the pending form changes were saved. Rows nobody touched count with
     * their current DB value, and so do rows added since the page loaded, so
     * another admin's save isn't ignored. Only users
     * with a pending assigning change are returned, so a controller who already
     * holds two assignments from before the limit was switched on isn't
     * flagged on every save, only when someone edits one of their rows.
     *
     * @return array<int, int>
     */
    private function usersOverAssignmentLimit(): array
    {
        $saved = EventPosition::where('event_id', $this->event->id)
            ->pluck('assigned_position', 'id');

        $addedSinceLoad = EventPosition::where('event_id', $this->event->id)
            ->whereNotNull('assigned_position')
            ->whereNotIn('id', $this->registrants->pluck('id'))
            ->get()
            ->countBy('user_id');

        return $this->registrants
            ->groupBy('user_id')
            ->filter(function ($rows, $userId) use ($saved, $addedSinceLoad) {
                $assignedCount = $addedSinceLoad[$userId] ?? 0;
                $hasAssigningChange = false;

                foreach ($rows as $row) {
                    $changed = $this->rowChanged($row->id);
                    $position = $changed
                        ? $this->assignments[$row->id]['assigned_position'] ?? null
                        : $saved[$row->id] ?? null;

                    if (filled($position)) {
                        $assignedCount++;
                        $hasAssigningChange = $hasAssigningChange || $changed;
                    }
                }

                return $assignedCount > 1 && $hasAssigningChange;
            })
            ->keys()
            ->map(fn ($userId) => (int) $userId)
            ->values()
            ->all();
    }

    private function rowChanged(int $id): bool
    {
        $current = $this->normalizeAssignment($this->assignments[$id] ?? []);
        $original = $this->normalizeAssignment($this->originalAssignments[$id] ?? []);

        return $current !== $original;
    }

    /**
     * The "No position" option posts an empty string; treat it the same as a
     * never-assigned (null) row so picking it on an untouched row isn't a change.
     */
    private function normalizeAssignment(array $data): array
    {
        $data['assigned_position'] = filled($data['assigned_position'] ?? null)
            ? $data['assigned_position']
            : null;

        return $data;
    }

    /**
     * @return true|string|null true if persisted with a real change, an error
     *                          message if the row is invalid, or null if there
     *                          was nothing to do for this row.
     */
    private function persistAssignment(int $id): true|string|null
    {
        $data = $this->assignments[$id] ?? null;

        if (! $data) {
            return null;
        }

        // Nothing changed on the form for this row since it was loaded — skip
        // it rather than re-touching (and re-notifying about) an untouched row.
        if (! $this->rowChanged($id)) {
            return null;
        }

        if (blank($data['assigned_position'] ?? null)) {
            return $this->unassign($id, $data);
        }

        $validator = Validator::make($data, [
            'assigned_start' => ['required', 'date'],
            'assigned_end' => ['required', 'date', 'after:assigned_start'],
            'assigned_position' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            $registrant = $this->registrants->firstWhere('id', $id);
            $name = $registrant?->user
                ? "{$registrant->user->first_name} {$registrant->user->last_name}"
                : "registrant #{$id}";

            return "{$name}: ".implode(' ', $validator->errors()->all());
        }

        // $id always comes from $this->registrants (this event's own rows), so
        // this lookup can never cross into another event's data.
        $registrant = EventPosition::where('event_id', $this->event->id)->findOrFail($id);

        $this->assign($registrant, $data, isUpdate: true);

        // Move the baseline forward so re-clicking Save All without further
        // edits in the same session is a no-op instead of re-notifying.
        $this->originalAssignments[$id] = $data;

        return true;
    }

    private function assign(EventPosition $registrant, array $data, bool $isUpdate): void
    {
        $registrant->assigned_start = $data['assigned_start'];
        $registrant->assigned_end = $data['assigned_end'];
        $registrant->assigned_position = $data['assigned_position'];
        $registrant->position_status = 'assigned';

        // Changed while unpublished — any prior notification is stale, so
        // clear it and let the next publishPositions() call re-notify.
        $registrant->notified_at = $this->event->published ? now() : null;
        $registrant->save();

        if ($this->event->published) {
            Mail::to($registrant->user->email)->queue(new EventPositionAssigned($registrant, isUpdate: $isUpdate));
        }
    }

    /**
     * "No position": put the request back to pending, or drop the row if staff
     * added it by hand. No email is sent; the roster on the event page simply
     * stops listing them for that position.
     */
    private function unassign(int $id, array $data): ?true
    {
        $registrant = EventPosition::where('event_id', $this->event->id)->findOrFail($id);

        $this->originalAssignments[$id] = $data;

        if ($registrant->assigned_position === null) {
            return null;
        }

        $registrant->unassign();

        return true;
    }

    public function render()
    {
        return view('livewire.event-registrants');
    }
}
