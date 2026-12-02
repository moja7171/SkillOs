{{-- An «X یا Y» card (DECISIONS.md §77): rows, then when to pick which. --}}
@props(['comparison'])
<div {{ $attributes->class(['overflow-x-auto']) }}>
    <table class="nb-cmp">
        <thead><tr><th></th><th dir="auto">{{ $comparison->a }}</th><th dir="auto">{{ $comparison->b }}</th></tr></thead>
        <tbody>
            @foreach ($comparison->rows as $row)
                <tr><td class="font-semibold">{{ note_md($row['label']) }}</td><td>{{ note_md($row['a']) }}</td><td>{{ note_md($row['b']) }}</td></tr>
            @endforeach
            <tr><td class="font-semibold">کِی کدوم</td><td>{{ note_md($comparison->when_to_use['a']) }}</td><td>{{ note_md($comparison->when_to_use['b']) }}</td></tr>
        </tbody>
    </table>
</div>
