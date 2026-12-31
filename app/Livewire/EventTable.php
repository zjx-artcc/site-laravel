<?php

namespace App\Livewire;

use App\Models\Event;
use Livewire\Attributes\Url;
use Livewire\Component;

class EventTable extends Component
{
    /**
     * Sortable columns, and the direction each starts in when first clicked.
     */
    private const SORTS = [
        'title' => 'asc',
        'type' => 'asc',
        'start' => 'desc',
        'end' => 'desc',
        'hidden' => 'asc',
    ];

    // All three are kept in the URL so the list survives the visibility and delete forms,
    // which reload the page.
    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'sort')]
    public string $sortField = 'start';

    #[Url(as: 'dir')]
    public string $sortDirection = 'desc';

    public function sortBy(string $field): void
    {
        if (! array_key_exists($field, self::SORTS)) {
            return;
        }

        $this->sortDirection = match (true) {
            $field !== $this->sortField => self::SORTS[$field],
            $this->sortDirection === 'asc' => 'desc',
            default => 'asc',
        };
        $this->sortField = $field;
    }

    public function render()
    {
        // Both values can come straight from the query string.
        if (! array_key_exists($this->sortField, self::SORTS)) {
            $this->sortField = 'start';
        }

        if (! in_array($this->sortDirection, ['asc', 'desc'], true)) {
            $this->sortDirection = 'desc';
        }

        $words = preg_split('/\s+/', mb_strtolower($this->search), flags: PREG_SPLIT_NO_EMPTY);

        $events = Event::query()
            // Every word has to match somewhere: name, type, or featured field.
            ->where(function ($query) use ($words) {
                foreach ($words as $word) {
                    $query->where(fn ($sub) => $sub
                        ->whereRaw('LOWER(title) LIKE ?', ["%{$word}%"])
                        ->orWhereRaw('LOWER(type) LIKE ?', ["%{$word}%"])
                        ->orWhereRaw('LOWER(CAST(featured_fields AS TEXT)) LIKE ?', ["%{$word}%"]));
                }
            })
            ->orderBy($this->sortField, $this->sortDirection)
            ->when($this->sortField !== 'start', fn ($query) => $query->orderByDesc('start'))
            ->orderByDesc('id')
            ->get();

        return view('livewire.event-table', [
            'events' => $events,
            'columns' => [
                'title' => 'Name',
                'type' => 'Type',
                'start' => 'Start (GMT)',
                'end' => 'End (GMT)',
                'hidden' => 'Visibility',
            ],
        ]);
    }
}
