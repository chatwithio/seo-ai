<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Action needed for SEO AI</title></head>
<body style="font-family: Arial, sans-serif; color: #172033; line-height: 1.55;">
    <h1 style="font-size: 22px;">Action needed for SEO AI</h1>
    <p>Please update the settings below so we can continue your automated work.</p>
    @foreach ($issues as $issue)
        <h2 style="font-size: 17px;">{{ $issue['title'] }}@if ($issue['site']) · {{ $issue['site'] }}@endif</h2>
        <p>{{ $issue['detail'] }}</p>
        <p><a href="{{ $issue['url'] }}">{{ $issue['button'] }}</a></p>
    @endforeach
    <p>Once the settings are fixed, future scheduled runs use the updated connection.</p>
</body>
</html>
