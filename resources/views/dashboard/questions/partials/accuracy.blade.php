<section class="qb-panel">
    <h2 class="qb-subtitle">{{ $title }}</h2>
    <ul class="qb-bars">
        @foreach ($rows as $name => $row)
            @php $accuracy = $row['accuracy'] ?? (int) round($row['correct'] / $row['total'] * 100); @endphp
            <li>
                <span class="qb-bar-name">{{ $row['name'] ?? $name }}</span>
                <span class="qb-bar-value">{{ $accuracy }}% <span class="qb-muted">{{ $row['correct'] }}/{{ $row['total'] }}</span></span>
                <span class="qb-bar" aria-hidden="true"><span style="width: {{ $accuracy }}%"></span></span>
            </li>
        @endforeach
    </ul>
</section>
