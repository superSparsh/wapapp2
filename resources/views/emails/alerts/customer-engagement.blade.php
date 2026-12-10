<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subject ?? 'We are here to help' }}</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, sans-serif;
            background-color: #f5f5f5;
            margin: 0;
            padding: 20px 0;
            color: #333;
            line-height: 1.6;
        }
        .container {
            max-width: 600px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
            overflow: hidden;
        }
        .header {
            background: #075E54;
            padding: 40px 30px;
            text-align: center;
        }
        .header img { height: 50px; margin-bottom: 20px; }
        .header h1 {
            font-size: 22px;
            font-weight: 600;
            margin: 0 0 8px 0;
            color: white;
        }
        .header p {
            font-size: 15px;
            margin: 0;
            color: rgba(255, 255, 255, 0.9);
        }
        .content { padding: 40px 30px; }
        .greeting { font-size: 16px; color: #333; margin-bottom: 20px; }
        .section {
            margin: 28px 0;
            background: #f7faf9;
            border-radius: 8px;
            padding: 20px;
            border-left: 4px solid #075E54;
        }
        .section p { margin: 0 0 10px 0; }
        .section p:last-child { margin-bottom: 0; }
        .cta-wrap { text-align: center; margin: 32px 0 16px; }
        .button {
            background: #25d366;
            color: white !important;
            padding: 14px 28px;
            text-decoration: none;
            border-radius: 6px;
            display: inline-block;
            font-weight: 600;
            font-size: 15px;
        }
        .link {
            color: #075E54;
            font-weight: 500;
            word-break: break-all;
        }
        .footer {
            background: #f8f9fa;
            padding: 25px 30px;
            text-align: center;
            border-top: 1px solid #e9ecef;
        }
        .footer p { font-size: 14px; color: #666; margin: 0 0 12px 0; }
        .company-name { font-weight: 600; color: #075E54; }
    </style>
</head>
<body>
@php
    $name = trim((string) ($customer_name ?? 'there'));
    $scheduleUrl = (string) ($schedule_url ?? 'https://calendly.com/tekpro-connect/25min');
    $segment = (string) ($segment ?? 'quiet');
    $intro = match ($segment) {
        'never_sent' => 'We noticed your WapApp account is connected, but you have not sent messages on the platform yet. We wanted to check in and make sure everything is set up smoothly for you.',
        'inactive' => 'We noticed it has been a while since you last used WapApp for messaging. We just wanted to check whether anything is blocking you from getting value from the platform.',
        default => 'We noticed your WapApp usage has been quiet recently. We just wanted to check whether you are facing any difficulty using the platform.',
    };
@endphp
    <div class="container">
        <div class="header">
            <img src="{{ $logoUrl ?? \App\Domains\Alerts\Support\EmailBrandAssets::logoPublicUrl() }}" alt="{{ config('app.name', 'WAPAPP') }}">
            <h1>WapApp</h1>
            <p>We are here if you need a hand</p>
        </div>

        <div class="content">
            <div class="greeting">Hi {{ $name }},</div>

            <p>{{ $intro }}</p>

            <div class="section">
                <p><strong>Common things we can help with:</strong></p>
                <p>• Connecting or verifying your WhatsApp number</p>
                <p>• Creating and getting templates approved</p>
                <p>• Sending your first campaign or inbox replies</p>
                <p>• Understanding wallet, delivery, or account setup</p>
            </div>

            <p>If something feels confusing, stuck, or you are not sure where to start, we would be happy to hop on a short call and walk through it with you.</p>

            <div class="cta-wrap">
                <a href="{{ $scheduleUrl }}" class="button" target="_blank" rel="noopener noreferrer">Schedule a 25-min call</a>
            </div>
            <p style="text-align:center;font-size:13px;color:#666;">
                Or open this link:<br>
                <a class="link" href="{{ $scheduleUrl }}" target="_blank" rel="noopener noreferrer">{{ $scheduleUrl }}</a>
            </p>

            <p style="margin-top:28px;">No pressure at all — we just want to make sure WapApp is working well for you.</p>
            <p>Warm regards,<br>Team <span class="company-name">Tekkonnectpro IT Services</span></p>
        </div>

        <div class="footer">
            <p>You are receiving this because your WapApp WhatsApp number is connected and we have not seen recent messaging activity.</p>
            <p>Once you start sending again, these check-in emails will stop automatically.</p>
        </div>
    </div>
</body>
</html>
