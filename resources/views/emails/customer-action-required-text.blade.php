Action needed for SEO AI

Please update the settings below so we can continue your automated work.

@foreach ($issues as $issue)
{{ $issue['title'] }}@if ($issue['site']) · {{ $issue['site'] }}@endif

{{ $issue['detail'] }}
{{ $issue['button'] }}: {{ $issue['url'] }}

@endforeach
Once the settings are fixed, future scheduled runs use the updated connection.
