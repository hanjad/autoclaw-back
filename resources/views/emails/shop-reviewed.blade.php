<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shop review</title>
    <style>
        #open-shop {
            display: inline-block;
            padding: 10px 20px;
            font-size: 16px;
            color: #fff;
            background-color: #007BFF;
            text-decoration: none;
            border-radius: 5px;
        }
    </style>
</head>
<body>
    @if ($decision === 'approve')
        <h1>Your shop is verified</h1>
        <p>Good news: <strong>{{ $shop->name }}</strong> has passed review. Buyers now see a Verified badge on your products.</p>
    @elseif ($decision === 'reject')
        <h1>Your shop needs changes</h1>
        <p>We couldn't verify <strong>{{ $shop->name }}</strong> yet.</p>
        <p><strong>Reason:</strong> {{ $reason }}</p>
        <p>Fix the issue and submit your documents again.</p>
    @else
        <h1>Your shop has been suspended</h1>
        <p><strong>{{ $shop->name }}</strong> is suspended and its products are hidden from buyers.</p>
        <p><strong>Reason:</strong> {{ $reason }}</p>
        <p>If you think this is a mistake, reply to this email.</p>
    @endif

    <p><a href="{{ $url }}" id="open-shop">Open my shop</a></p>
    <p>or copy and paste this link into your browser:</p>
    <p>{{ $url }}</p>
    <h6>Best regards,<br>The Team</h6>
</body>
</html>
