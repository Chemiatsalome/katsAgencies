<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('legal.platform_name') }} – {{ $title }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1f2937; max-width: 760px; margin: 0 auto; padding: 2rem 1.5rem 4rem; line-height: 1.6; }
        h1 { font-size: 1.4rem; margin-bottom: 0.25rem; }
        h2 { font-size: 1.1rem; margin-top: 2rem; border-bottom: 1px solid #e5e7eb; padding-bottom: 0.3rem; }
        .meta { color: #6b7280; font-size: 0.9rem; margin-bottom: 1.5rem; }
        .notice { background: #fff7ed; border: 1px solid #fed7aa; border-radius: 8px; padding: 1rem 1.25rem; font-size: 0.9rem; margin-bottom: 2rem; }
        ul { padding-left: 1.4rem; }
        a.back { font-size: 0.9rem; }
    </style>
</head>
<body>
    <p><a class="back" href="{{ url()->previous() }}">&larr; Back</a></p>

    <h1>{{ config('legal.platform_name') }} – {{ $title }}</h1>

    @if ($document)
        <p class="meta">
            Version: {{ $document->version }}<br>
            Effective date: {{ $document->effectiveDateForDisplay()->format('d F Y') }}<br>
            Website: {{ config('legal.website') }}
        </p>

        {!! $document->renderedContent() !!}
    @else
        <div class="notice">
            <strong>This {{ $title }} is not yet available.</strong> Please check back soon.
        </div>
    @endif
</body>
</html>
