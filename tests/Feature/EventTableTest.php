<?php

use App\Enums\EventType;
use App\Livewire\EventTable;
use App\Models\Event;
use Livewire\Livewire;

beforeEach(function () {
    foreach (['Bravo' => 5, 'Alpha' => -3, 'Charlie' => 1] as $title => $days) {
        Event::create([
            'title' => $title,
            'description' => 'desc',
            'start' => now()->addDays($days),
            'end' => now()->addDays($days)->addHours(2),
            'type' => EventType::HOME,
            'featured_fields' => [],
            'hidden' => $title === 'Bravo',
        ]);
    }
});

test('events are listed newest start date first by default', function () {
    Livewire::test(EventTable::class)->assertSeeInOrder(['Bravo', 'Charlie', 'Alpha']);
});

test('clicking a column sorts by it and clicking again reverses it', function () {
    Livewire::test(EventTable::class)
        ->call('sortBy', 'title')
        ->assertSeeInOrder(['Alpha', 'Bravo', 'Charlie'])
        ->call('sortBy', 'title')
        ->assertSeeInOrder(['Charlie', 'Bravo', 'Alpha'])
        ->call('sortBy', 'start')
        ->assertSeeInOrder(['Bravo', 'Charlie', 'Alpha'])
        ->call('sortBy', 'hidden')
        ->assertSeeInOrder(['Charlie', 'Alpha', 'Bravo']);
});

test('unknown sort values from the URL fall back to the default order', function () {
    Livewire::withQueryParams(['sort' => 'password', 'dir' => 'sideways'])
        ->test(EventTable::class)
        ->assertSet('sortField', 'start')
        ->assertSet('sortDirection', 'desc')
        ->assertSeeInOrder(['Bravo', 'Charlie', 'Alpha']);
});

test('events can be searched by name, type and featured field', function () {
    Event::where('title', 'Alpha')->update(['type' => EventType::FRIDAY_NIGHT_OPERATIONS]);
    Event::where('title', 'Bravo')->first()->update(['featured_fields' => ['KMCO']]);

    Livewire::test(EventTable::class)
        ->set('search', 'charl')
        ->assertSee('Charlie')->assertDontSee('Alpha')->assertDontSee('Bravo')
        ->set('search', 'friday night')
        ->assertSee('Alpha')->assertDontSee('Bravo')->assertDontSee('Charlie')
        ->set('search', 'kmco')
        ->assertSee('Bravo')->assertDontSee('Alpha')->assertDontSee('Charlie')
        ->set('search', 'bravo friday')
        ->assertSee('No events match');
});
