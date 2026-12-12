<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>DigiDining 2FA recovery</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:Arial,sans-serif;color:#1f2937;">
    <div style="max-width:620px;margin:28px auto;padding:0 14px;">
        <div style="background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
            <div style="background:#111827;padding:22px 28px;">
                <div style="color:#ffffff;font-size:18px;font-weight:700;letter-spacing:0.02em;">DigiDining</div>
            </div>
            <div style="padding:30px 28px;">
                <p style="margin:0 0 10px;color:#e34234;font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;">2FA recovery</p>
                <h1 style="margin:0 0 14px;font-size:24px;line-height:1.3;color:#111827;">Recover your sign-in access</h1>
                <p style="margin:0 0 14px;font-size:14px;line-height:1.65;color:#374151;">
                    Use the link below to reset your two-factor authentication and sign in again.
                </p>

                <p style="margin:20px 0;">
                    <a href="{{ $recoveryLink }}" style="display:inline-block;padding:12px 18px;border-radius:8px;background:#e34234;color:#ffffff;text-decoration:none;font-weight:700;">
                        Recover 2FA Access
                    </a>
                </p>

                <ul style="margin:0 0 18px 18px;padding:0;color:#374151;">
                    <li style="margin:0 0 8px;font-size:14px;line-height:1.6;">This link expires in <strong>{{ $ttlMinutes }} minutes</strong>.</li>
                    <li style="margin:0 0 8px;font-size:14px;line-height:1.6;">It can only be used once.</li>
                </ul>
            </div>
            <div style="padding:18px 28px 24px;font-size:12px;line-height:1.6;color:#6b7280;background:#fafafa;border-top:1px solid #e5e7eb;">
                If you did not request this, ignore this message and contact support immediately.<br />
                DigiDining Security Team
            </div>
        </div>
    </div>
</body>
</html>
