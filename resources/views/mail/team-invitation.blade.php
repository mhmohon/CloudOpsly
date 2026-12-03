<x-mail::message>
# You are invited

@if ($newWorkspace)
{{ $inviter }} invited you to {{ config('app.name') }} with a workspace of your own. You can add your own servers, sites and GitHub account there, and nobody else sees them.
@else
{{ $inviter }} invited you to {{ config('app.name') }} as **{{ $role }}**, to work with its servers and sites.
@endif

<x-mail::button :url="$url">
Accept the invitation
</x-mail::button>

The link works once and expires in {{ $days }} days. If you did not expect this, you can ignore it.
</x-mail::message>
