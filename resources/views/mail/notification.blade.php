<!doctype html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2933; line-height: 1.5;">
    <p style="color: #6b7280; margin: 0 0 12px;">{{ $firmName }}</p>
    <h2 style="margin: 0 0 12px;">{{ $heading }}</h2>
    @if ($text)
        <p style="margin: 0 0 16px;">{{ $text }}</p>
    @endif
    @if ($url)
        <p style="margin: 0 0 24px;"><a href="{{ $url }}">Open in Toza</a></p>
    @endif
    <p style="color: #6b7280; font-size: 12px; margin: 0;">
        You receive this because email reminders are switched on in your notification settings.
    </p>
</body>
</html>