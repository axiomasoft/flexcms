@php($point = $terms['delivery']['pickupPoint'])
<section>
    @foreach ($terms['lines'] as $line)
        <h3>{{ $line['name'] }} · {{ $line['alias'] }}</h3>
        {{ $line['quantity'] }} × {{ number_format($line['unitPriceMinor']/100, 2, ',', ' ') }} ₽
    @endforeach
    <p>Самовывоз · {{ $point['name'] }} · {{ $point['openingHours'] }}<br>
        {{ $point['address']['city'] }}, {{ implode(', ', $point['address']['lines']) }}</p>
    <strong>Итого {{ number_format($terms['totals']['totalMinor']/100, 2, ',', ' ') }} ₽</strong>
    <small>{{ $terms['saleTermsVersion'] }}</small>
</section>
