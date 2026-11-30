<x-mail::message>
# {{ $notice->title }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
<x-mail::button :url="$notice->url">
Open in the panel
</x-mail::button>
</x-mail::message>
