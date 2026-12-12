<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>DigiDining PIN recovery</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:Arial,sans-serif;color:#1f2937;">
    <div style="max-width:620px;margin:28px auto;padding:0 14px;">
        <div style="background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
            <div style="background:#111827;padding:22px 28px;">
                <div style="color:#ffffff;font-size:18px;font-weight:700;letter-spacing:0.02em;">DigiDining</div>
            </div>
            <div style="padding:30px 28px;">
                <p style="margin:0 0 10px;color:#e34234;font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;">PIN recovery</p>
                <h1 style="margin:0 0 14px;font-size:24px;line-height:1.3;color:#111827;">Your one-time code</h1>
                <p style="margin:0 0 14px;font-size:14px;line-height:1.65;color:#374151;">Use the code below to set a new action PIN in Security settings.</p>

                <div style="margin:18px 0;padding:16px 18px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:10px;text-align:center;">
                    <span style="display:inline-block;font-size:30px;font-weight:700;letter-spacing:8px;color:#111827;">{{ $code }}</span>
                </div>

                <ul style="margin:0 0 18px 18px;padding:0;color:#374151;">
                    <li style="margin:0 0 8px;font-size:14px;line-height:1.6;">This code expires in <strong>{{ $ttlMinutes }} minutes</strong>.</li>
                    <li style="margin:0 0 8px;font-size:14px;line-height:1.6;">Do not share this code with anyone.</li>
                </ul>
            </div>
            <div style="padding:18px 28px 24px;font-size:12px;line-height:1.6;color:#6b7280;background:#fafafa;border-top:1px solid #e5e7eb;">
                If you did not request PIN recovery, secure your account and contact your administrator.<br />
                DigiDining Security Team
            </div>
        </div>
    </div>
</body>
</html>
