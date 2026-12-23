{{--
    Flash/validation alerts plus anything a Livewire component dispatches as
    $this->dispatch('notify', type: ..., message: ...). Every layout needs one,
    or those notifications vanish silently.
--}}
<div
    x-data="{
        alerts: [
            @if ($errors->any())
                { id: 'validation', type: 'error', message: @js(implode(' ', $errors->all())) },
            @endif
            @if (session('error'))
                { id: 'session-error', type: 'error', message: @js(session('error')) },
            @endif
            @if (session('success'))
                { id: 'session-success', type: 'success', message: @js(session('success')) },
            @endif
        ]
    }"
    x-on:notify.window="alerts.push({ id: Date.now() + '-' + Math.random(), type: $event.detail.type ?? 'info', message: $event.detail.message })"
    {{ $attributes->merge(['class' => 'flex flex-col gap-2']) }}
>
    <template x-for="alert in alerts" :key="alert.id">
        <div
            role="alert"
            class="alert"
            :class="{
                'alert-error': alert.type === 'error',
                'alert-success': alert.type === 'success',
                'alert-warning': alert.type === 'warning',
                'alert-info': alert.type === 'info',
            }"
        >
            <span x-text="alert.message" class="whitespace-normal"></span>
            <button type="button" class="btn btn-ghost btn-sm" @click="alerts = alerts.filter(a => a.id !== alert.id)">Close</button>
        </div>
    </template>
</div>
