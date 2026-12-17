<?php

namespace App\View\Components;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\View\Component;

class ZuluTime extends Component
{
    /** ZJX's local time zone, used unless a view passes its own. */
    public const DEFAULT_TIMEZONE = 'America/New_York';

    public ?Carbon $local;

    public ?Carbon $zulu;

    /**
     * Renders a time on a 24-hour clock in local time with Zulu in brackets,
     * e.g. "Oct 28, 2026 14:30 EDT (1830z)".
     * Pass a custom PHP date $format to change the local part, e.g. format="H:i" for time only,
     * and $timezone to show a zone other than ZJX's.
     */
    public function __construct(
        DateTimeInterface|string|null $time,
        public string $format = 'M j, Y H:i',
        string $timezone = self::DEFAULT_TIMEZONE,
    ) {
        $this->zulu = $time ? Carbon::parse($time)->utc() : null;
        $this->local = $this->zulu?->copy()->setTimezone($timezone);
    }

    public function render(): View|Closure|string
    {
        return view('components.zulu-time');
    }
}
