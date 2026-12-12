<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Verify your DigiDining account</title>
  <style>
    body { margin: 0; padding: 0; background: #f4f6f8; font-family: Arial, sans-serif; color: #1f2937; }
    .container { max-width: 620px; margin: 28px auto; padding: 0 14px; }
    .card { background: #ffffff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
    .header { background: #111827; padding: 22px 28px; }
    .brand { color: #ffffff; font-size: 18px; font-weight: 700; letter-spacing: 0.02em; }
    .content { padding: 30px 28px; }
    .eyebrow { margin: 0 0 10px; color: #e34234; font-size: 12px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; }
    h1 { margin: 0 0 14px; font-size: 24px; line-height: 1.3; color: #111827; }
    p { margin: 0 0 14px; font-size: 14px; line-height: 1.65; color: #374151; }
    ul { margin: 0 0 18px 18px; padding: 0; color: #374151; }
    li { margin: 0 0 8px; font-size: 14px; line-height: 1.6; }
    .btn-wrap { margin: 22px 0 20px; }
    .btn { display: inline-block; background: #e34234; color: #ffffff !important; text-decoration: none; padding: 12px 22px; border-radius: 8px; font-size: 14px; font-weight: 700; }
    .divider { height: 1px; background: #e5e7eb; margin: 22px 0; }
    .link { word-break: break-all; font-size: 12px; color: #6b7280; }
    .footer { padding: 18px 28px 24px; font-size: 12px; line-height: 1.6; color: #6b7280; background: #fafafa; border-top: 1px solid #e5e7eb; }
  </style>
</head>
<body>
  <div class="container">
    <div class="card">
      <div class="header">
        <div class="brand">DigiDining</div>
      </div>
      <div class="content">
        <p class="eyebrow">Account Verification</p>
        <h1>Verify your email address</h1>
        <p>Hello {{ $user->name }},</p>
        <p>Thank you for registering with DigiDining. Please verify your email address to activate your account and continue with setup.</p>
        <ul>
          <li>The verification link is valid for <strong>48 hours</strong>.</li>
          <li>If the button does not open, use the direct link below.</li>
        </ul>

        <div class="btn-wrap">
          <a href="{{ $verificationUrl }}" class="btn">Verify Email Address</a>
        </div>

        <div class="divider"></div>
        <p class="link">{{ $verificationUrl }}</p>
      </div>
      <div class="footer">
        If you did not create a DigiDining account, no action is required.<br />
        DigiDining Support
      </div>
    </div>
  </div>
</body>
</html>
