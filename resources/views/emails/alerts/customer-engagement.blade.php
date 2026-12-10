<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subject ?? 'Checking in from WapApp' }}</title>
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
            padding: 36px 30px;
            text-align: center;
        }
        .header img { height: 48px; margin-bottom: 16px; }
        .header h1 {
            font-size: 22px;
            font-weight: 600;
            margin: 0 0 6px 0;
            color: white;
            letter-spacing: 0.02em;
        }
        .header p {
            font-size: 14px;
            margin: 0;
            color: rgba(255, 255, 255, 0.88);
        }
        .content { padding: 36px 30px; }
        .greeting { font-size: 16px; color: #333; margin-bottom: 18px; }
        .content p { margin: 0 0 16px 0; font-size: 15px; }
        .cta-wrap { text-align: center; margin: 28px 0 14px; }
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
        .signoff { margin-top: 28px; }
        .company-name { font-weight: 600; color: #075E54; }
        .footer {
            background: #f8f9fa;
            padding: 22px 30px;
            text-align: center;
            border-top: 1px solid #e9ecef;
        }
        .footer p { font-size: 13px; color: #666; margin: 0 0 10px 0; }
        .footer p:last-child { margin-bottom: 0; }
    </style>
</head>
<body>
@php
    $name = trim((string) ($customer_name ?? 'there'));
    $scheduleUrl = (string) ($schedule_url ?? 'https://calendly.com/tekpro-connect/25min');
@endphp
    <div class="container">
        <div class="header">
            <img src="{{ $logoUrl ?? \App\Domains\Alerts\Support\EmailBrandAssets::logoPublicUrl() }}" alt="WapApp">
            <h1>WapApp</h1>
            <p>A quick check-in from our team</p>
        </div>

        <div class="content">
            <div class="greeting">Hi {{ $name }},</div>

            <p>We hope you are doing well. We noticed that your WapApp account has been quiet lately, and we wanted to check in.</p>

            <p>If you are facing any difficulty using the platform — or simply need a walkthrough to get started again — our team is happy to help on a short call.</p>

            <div class="cta-wrap">
                <a href="{{ $scheduleUrl }}" class="button" target="_blank" rel="noopener noreferrer">Schedule a 25-min call</a>
            </div>
            <p style="text-align:center;font-size:13px;color:#666;">
                Or use this link:<br>
                <a class="link" href="{{ $scheduleUrl }}" target="_blank" rel="noopener noreferrer">{{ $scheduleUrl }}</a>
            </p>

            <p>There is no pressure at all. We simply want to make sure WapApp is working smoothly for you.</p>

            <p class="signoff">
                Warm regards,<br>
                <span class="company-name">Team WapApp</span>
            </p>
        </div>

        <div class="footer">
            <p>You are receiving this because your WhatsApp number is connected on WapApp and we have not seen recent messaging activity.</p>
            <p>These emails stop automatically once you start sending again.</p>
        </div>
    </div>
</body>
</html>
