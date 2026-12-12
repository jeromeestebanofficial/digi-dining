<x-mail::message>
# {{ $title }}

Hello {{ $name }},

{{ $body }}

Please review this update in your DigiDining dashboard.

<x-mail::button :url="rtrim(config('services.tenant.frontend_url', config('app.url')), '/').'/notifications'">
Open Notifications
</x-mail::button>

Regards,<br>
{{ config('app.name') }} Notifications
</x-mail::message>
