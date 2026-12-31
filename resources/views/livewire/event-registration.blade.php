<div class="card-body bg-neutral">
    <div class="flex items-center justify-between gap-2">
        <h2 class="card-title">Request Positions</h2>
        @if ($registrations->isNotEmpty())
            <span class="badge badge-success badge-sm gap-1">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd" /></svg>
                {{ $registrations->count() }} {{ Str::plural('request', $registrations->count()) }} submitted
            </span>
        @endif
    </div>

    @if (empty($positions))
        <p class="text-sm opacity-70 mt-2">No positions are available to request for this event yet.</p>
    @else
        @if ($registrations->isNotEmpty())
            <ul class="flex flex-col gap-2 mt-2">
                @foreach ($registrations as $registration)
                    <li wire:key="registration-{{ $registration->id }}" class="flex items-start justify-between gap-3 rounded-box bg-base-100/10 p-3">
                        <div class="flex flex-col gap-0.5 min-w-0">
                            <span class="font-semibold">{{ str_replace('_', ' ', $registration->requested_position) }}</span>
                            <span class="text-sm opacity-80">
                                {{ $registration->start->utc()->format('Y-m-d H:i') }}Z &ndash; {{ $registration->end->utc()->format('Y-m-d H:i') }}Z
                            </span>
                            @if ($registration->notes)
                                <span class="text-sm opacity-70 break-words">{{ $registration->notes }}</span>
                            @endif
                        </div>
                        <button
                            wire:key="withdraw-{{ $registration->id }}"
                            type="button"
                            class="btn btn-error btn-outline btn-sm shrink-0"
                            wire:click="destroy({{ $registration->id }})"
                            wire:loading.attr="disabled"
                            wire:target="destroy({{ $registration->id }})"
                            wire:confirm="Withdraw your request for {{ str_replace('_', ' ', $registration->requested_position) }}? This cannot be undone."
                        >
                            Withdraw
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif

        @if (empty($this->availablePositions))
            <p class="text-sm opacity-70 mt-2">You have requested every position on this event.</p>
        @else
            <form wire:submit.prevent="store" class="flex flex-col gap-4 w-full mt-2">
                @if ($registrations->isNotEmpty())
                    <h3 class="font-semibold">Request another position</h3>
                @endif

                @if ($errors->any())
                    <div class="alert alert-error text-sm">
                        <ul class="list-disc list-inside">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label for="selectedPosition" class="flex flex-col gap-1">
                        <span class="label-text font-semibold">Position</span>
                        <select
                            id="selectedPosition"
                            wire:model.live="selectedPosition"
                            class="select select-bordered w-full @error('selectedPosition') select-error @enderror"
                        >
                            <option value="" disabled>Select a position</option>

                            @foreach ($this->availablePositions as $p)
                                <option value="{{ $p }}">
                                    {{ str_replace('_', ' ', $p) }}
                                </option>
                            @endforeach
                        </select>
                        @error('selectedPosition')
                            <span class="text-error text-xs">{{ $message }}</span>
                        @enderror
                    </label>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <label for="start" class="flex flex-col gap-1">
                            <span class="label-text font-semibold">Start (Z)</span>
                            <input
                                id="start"
                                type="datetime-local"
                                wire:model.live="start"
                                name="start"
                                min="{{ $event->start->utc()->format('Y-m-d\TH:i') }}"
                                max="{{ $event->end->utc()->format('Y-m-d\TH:i') }}"
                                class="input input-bordered w-full @error('start') input-error @enderror"
                            >
                            @error('start')
                                <span class="text-error text-xs">{{ $message }}</span>
                            @enderror
                        </label>

                        <label for="end" class="flex flex-col gap-1">
                            <span class="label-text font-semibold">End (Z)</span>
                            <input
                                id="end"
                                type="datetime-local"
                                wire:model.live="end"
                                name="end"
                                min="{{ $event->start->utc()->format('Y-m-d\TH:i') }}"
                                max="{{ $event->end->utc()->format('Y-m-d\TH:i') }}"
                                class="input input-bordered w-full @error('end') input-error @enderror"
                            >
                            @error('end')
                                <span class="text-error text-xs">{{ $message }}</span>
                            @enderror
                        </label>
                    </div>
                </div>

                <label for="notes" class="flex flex-col gap-1">
                    <div class="flex items-baseline justify-between">
                        <span class="label-text font-semibold">Additional Notes</span>
                        <span class="text-xs opacity-60">{{ strlen($notes ?? '') }}/500</span>
                    </div>
                    <textarea
                        id="notes"
                        wire:model.live="notes"
                        class="textarea textarea-bordered w-full @error('notes') textarea-error @enderror"
                        rows="3"
                        maxlength="500"
                        placeholder="Eg. Operating on a solo cert"
                    ></textarea>
                    @error('notes')
                        <span class="text-error text-xs">{{ $message }}</span>
                    @enderror
                </label>

                <div class="flex justify-end">
                    <button class="btn btn-primary w-full sm:w-auto" type="submit" wire:loading.attr="disabled" wire:target="store">
                        <span wire:loading.remove wire:target="store">Request Position</span>
                        <span wire:loading wire:target="store" class="loading loading-spinner loading-sm"></span>
                    </button>
                </div>
            </form>
        @endif
    @endif
</div>
