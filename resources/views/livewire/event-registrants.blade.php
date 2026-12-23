<div>
    @if ($this->canAssign)
        <div class="card bg-base-100 border border-base-300 w-full lg:w-1/2 mb-5">
            <div class="card-body">
                <h2 class="card-title">Assign a Controller</h2>
                <p class="text-sm opacity-70">
                    Put any rostered controller on a position, even if they didn't request it. This saves straight away.
                </p>

                @if (empty($positions))
                    <p class="text-sm opacity-70">Add a position to this event first.</p>
                @else
                    <form wire:submit.prevent="assignController" class="flex flex-col gap-4">
                        <div class="flex flex-col gap-1">
                            @if ($this->selectedController)
                                <span class="font-semibold">Controller</span>
                                <div wire:key="controller-selected" class="flex items-center justify-between gap-2 rounded-box border border-base-300 bg-base-200 py-2 px-3">
                                    <span>{{ $this->selectedController->first_name }} {{ $this->selectedController->last_name }} ({{ $this->selectedController->id }})</span>
                                    <button type="button" wire:click="clearController" class="btn btn-ghost btn-xs">Change</button>
                                </div>
                            @else
                                <label for="controllerSearch" class="font-semibold">Controller</label>
                                <input
                                    wire:key="controller-search"
                                    id="controllerSearch"
                                    type="text"
                                    autocomplete="off"
                                    wire:model.live.debounce.300ms="controllerSearch"
                                    wire:keydown.enter.prevent
                                    placeholder="Search by name or CID"
                                    class="input input-bordered w-full @error('manualUserId') input-error @enderror"
                                />
                                @if ($this->controllerResults->isNotEmpty())
                                    <ul class="menu w-full rounded-box border border-base-300 bg-base-200">
                                        @foreach ($this->controllerResults as $controller)
                                            <li wire:key="controller-{{ $controller->id }}">
                                                <button type="button" wire:click="selectController({{ $controller->id }})">
                                                    {{ $controller->first_name }} {{ $controller->last_name }} ({{ $controller->id }})
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @elseif (mb_strlen(trim($controllerSearch)) >= 2)
                                    <p class="text-sm opacity-70">No rostered controllers match.</p>
                                @endif
                            @endif
                            @error('manualUserId')
                                <span class="text-error text-xs">{{ $message }}</span>
                            @enderror
                        </div>

                        <label for="manualPosition" class="flex flex-col gap-1">
                            <span class="font-semibold">Position</span>
                            <select id="manualPosition" wire:model="manualPosition" class="select select-bordered w-full @error('manualPosition') select-error @enderror">
                                <option value="">Select position</option>
                                @foreach ($positions as $p)
                                    <option value="{{ $p }}">{{ str_replace('_', ' ', $p) }}</option>
                                @endforeach
                            </select>
                            @error('manualPosition')
                                <span class="text-error text-xs">{{ $message }}</span>
                            @enderror
                        </label>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <label for="manualStart" class="flex flex-col gap-1">
                                <span class="font-semibold">Start (Z)</span>
                                <input id="manualStart" type="datetime-local" wire:model="manualStart" class="input input-bordered w-full @error('manualStart') input-error @enderror">
                                @error('manualStart')
                                    <span class="text-error text-xs">{{ $message }}</span>
                                @enderror
                            </label>
                            <label for="manualEnd" class="flex flex-col gap-1">
                                <span class="font-semibold">End (Z)</span>
                                <input id="manualEnd" type="datetime-local" wire:model="manualEnd" class="input input-bordered w-full @error('manualEnd') input-error @enderror">
                                @error('manualEnd')
                                    <span class="text-error text-xs">{{ $message }}</span>
                                @enderror
                            </label>
                        </div>

                        <div>
                            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="assignController">Assign</button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    @endif

    @unless (sizeof($registrants) == 0)
        <p class="text-sm opacity-70 mb-2">
            @if ($event->allow_multiple_assignments)
                Controllers on this event can be assigned more than one position.
            @else
                Each controller can be assigned one position on this event. Set their other requests to "No position".
            @endif
        </p>
        <div class="overflow-x-auto">
            <table class='table table-zebra table-md w-max border-2 border-base-300'>
                <thead>
                <tr class='text-xl font-bold'>
                    <th colspan='2'>Registrants</th>
                    <th colspan='4'>
                        @if(!$publishedPositions)
                            <button wire:click="publishPositions" type="button" class="btn btn-primary">
                                Publish Positions
                            </button>
                        @else
                            <button wire:click="unpublishPositions" type="button" class="btn btn-error">
                                Unpublish Positions
                            </button>
                        @endif

                    </th>
                </tr>
                <tr>
                    <th>Final Position</th>
                    <th>Assigned Time (Zulu)</th>
                    <th>Name</th>
                    <th>Position Requested</th>
                    <th>Requested Time (Zulu)</th>
                    <th>Notes</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($registrants as $registrant)
                    <tr wire:key="registrant-{{ $registrant->id }}">
                        <td class='border-r-1 border-base-300'>
                            <select name="presetPositions" class="select" wire:model="assignments.{{ $registrant->id }}.assigned_position" @disabled(!$this->canAssign)>
                                <option disabled selected>Select position</option>
                                <option value="">No position</option>
                                @foreach ($positions as $p)
                                    <option value="{{ $p }}">
                                        {{ str_replace('_', ' ', $p) }}
                                    </option>
                                @endforeach
                            </select>
                        </td>
                        <td class='border-r-1 border-base-300'>
                            <div class="flex flex-col gap-1">
                                <input type="datetime-local" name="assigned_start" wire:model="assignments.{{ $registrant->id }}.assigned_start"
                                       class="input input-bordered input-sm w-full" required @disabled(!$this->canAssign)>
                                <input type="datetime-local" name="assigned_end" wire:model="assignments.{{ $registrant->id }}.assigned_end"
                                       class="input input-bordered input-sm w-full" required @disabled(!$this->canAssign)>
                            </div>
                        </td>
                        <td class='border-r-1 border-base-300'>{{ $registrant->user->first_name }} {{ $registrant->user->last_name }}</td>
                        <td class='border-r-1 border-base-300'>
                            @if ($registrant->isStaffAdded())
                                <span class="opacity-70">Added by staff</span>
                            @else
                                {{ $registrant->requested_position }}
                            @endif
                        </td>
                        <td class='border-r-1 border-base-300'>
                            @if ($registrant->isStaffAdded())
                                <span class="opacity-50">&mdash;</span>
                            @else
                                <div class="flex flex-col text-sm leading-tight">
                                    <span>{{ $registrant->start }}</span>
                                    <span>{{ $registrant->end }}</span>
                                </div>
                            @endif
                        </td>
                        <td class='border-r-1 border-base-300 max-w-2xs'>
                            @if ($registrant->notes)
                                <span class="block truncate" title="{{ $registrant->notes }}">{{ $registrant->notes }}</span>
                            @else
                                <span class="opacity-50">&mdash;</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>

        @if ($this->canAssign)
            <button wire:click="saveAll" type="button" class="btn btn-primary mt-4">
                Save All
            </button>
        @endif
    @else
        <h1>There are no registered controllers.</h1>
    @endunless
</div>
