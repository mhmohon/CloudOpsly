<x-mail::message>
# You are invited

{{ $inviter }} invited you to {{ config('app.name') }} as **{{ $role }}**, to work with its servers and sites.

<x-mail::button :url="$url">
Accept the invitation
</x-mail::button>

The link works once and expires in {{ $days }} days. If you did not expect this, you can ignore it.
</x-mail::message>
