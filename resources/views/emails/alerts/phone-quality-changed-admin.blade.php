<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WhatsApp quality change (admin)</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: #333; line-height: 1.5;">
    <p>WhatsApp phone quality / messaging limit changed for a customer:</p>
    <ul>
        <li><strong>Customer:</strong> {{ $user_name !== '' ? $user_name : 'N/A' }}</li>
        <li><strong>Customer email:</strong> {{ $customer_email ?? 'N/A' }}</li>
        <li><strong>Company / tenant:</strong> {{ $company_name ?? tenant('name') ?? 'N/A' }}</li>
        <li><strong>Phone:</strong> {{ $phone }}@if(!empty($display_name)) ({{ $display_name }})@endif</li>
        <li><strong>Quality:</strong>
            @if(($old_quality ?? null) != ($new_quality ?? null))
                {{ $old_quality ?? 'N/A' }} → {{ $new_quality ?? 'N/A' }}
            @else
                {{ $new_quality ?? 'N/A' }}
            @endif
        </li>
        <li><strong>Messaging limit tier:</strong>
            @if(($old_tier ?? null) != ($new_tier ?? null))
                {{ $old_tier ?? 'N/A' }} → {{ $new_tier ?? 'N/A' }}
            @else
                {{ $new_tier ?? 'N/A' }}
            @endif
        </li>
    </ul>
</body>
</html>
