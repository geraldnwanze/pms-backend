<x-mail::message>
# You've been invited to {{ $propertyName }}

@if (! empty($household))
{{ $inviterName }} has invited you to share their home at **{{ $propertyName }}** on {{ $appName }}, so you can see the bills and meters, pay, and raise maintenance requests together.
@else
{{ $inviterName }} has invited you to join the team for **{{ $propertyName }}** on {{ $appName }} as **{{ ucfirst($role) }}**.
@endif

To accept, sign in (or create an account) with **{{ $email }}** and open your invitations.

<x-mail::button :url="$acceptUrl">
Review invitation
</x-mail::button>

You'll only see this property's data once you accept. If you weren't expecting this, you can ignore this email.

Thanks,<br>
{{ $appName }}
</x-mail::message>
