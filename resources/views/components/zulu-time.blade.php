@if($zulu)
    <time datetime="{{ $zulu->toIso8601ZuluString() }}" {{ $attributes }}>{{ $local->format($format) }} {{ $local->format('T') }} ({{ $zulu->format('Hi') }}z)</time>
@endif
