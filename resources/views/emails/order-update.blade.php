<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $heading }}</title>
</head>
<body style="font-family: Arial, sans-serif; color: #111827;">
    <h2>{{ $heading }}</h2>
    <p>{{ $intro }}</p>

    <ul>
        @foreach ($lines as $line)
            <li>{{ $line['quantity'] }} × {{ $line['name'] }}: ₦{{ number_format($line['total']) }}</li>
        @endforeach
    </ul>
    <p><strong>Total: ₦{{ number_format($amount) }}</strong></p>

    @if ($delivery)
        <p><strong>Deliver to</strong><br>
            {{ $delivery['name'] }}, {{ $delivery['phone'] }}<br>
            {{ $delivery['address'] }}, {{ $delivery['city'] }}, {{ $delivery['state'] }}
            @if ($delivery['notes'])
                <br>Note: {{ $delivery['notes'] }}
            @endif
        </p>
    @endif

    <p><a href="{{ $url }}" style="display: inline-block; padding: 10px 20px; background: #4f46e5; color: #fff; text-decoration: none; border-radius: 6px;">View order</a></p>
    <p>{{ $url }}</p>
</body>
</html>
