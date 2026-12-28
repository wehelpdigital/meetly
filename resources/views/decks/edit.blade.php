{{--
    The deck editor (DecksController@edit): a full-window page of its own,
    built by public/deck-app/js/deck-editor-ui.js inside #dk. Slides are drawn
    by deck-render.js (the same drawing the meeting room and the video editor
    use); deck-library.js holds the ready-made layouts, templates and
    backgrounds; deck-editor.js keeps the deck, its undo and its saving. The
    emoji picker is the meeting room's (meet-emoji.js).

    ?present=1 opens it straight in full-screen presenting.
--}}
@php
    $v = fn (string $path) => \App\Services\Media\MediaStorage::versioned($path);
    $scripts = [
        'deck-app/js/deck-render.js', 'deck-app/js/deck-library.js', 'meet-app/js/meet-emoji.js',
        'deck-app/js/deck-editor.js', 'deck-app/js/deck-editor-panels.js', 'deck-app/js/deck-editor-ui.js',
    ];
@endphp
<!DOCTYPE html>
<html lang="en-PH">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#11120d">
    <meta name="meet-emoji-data" content="{{ $v('meet-app/js/meet-emoji-data.js') }}">
    <title>{{ $config['deck']['name'] }} · Decks · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.ico') }}" sizes="32x32">
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link rel="stylesheet" href="{{ $fontsUrl }}">
    <link href="https://fonts.bunny.net/css?family=outfit:400,500,600,700,800&display=swap" rel="stylesheet">{{-- LemonJuice.io type --}}
    <link rel="stylesheet" href="{{ $v('meet-app/vendor/boxicons/boxicons.min.css') }}">
    <link rel="stylesheet" href="{{ $v('meet-app/css/meet-emoji.css') }}">
    <link rel="stylesheet" href="{{ $v('deck-app/css/deck-editor.css') }}">
    <script src="{{ $v('meet-app/js/meet-choices.js') }}" defer></script>{{-- every dropdown opens a window of its choices --}}
</head>
<body class="dk-body">
    <div id="dk"><p class="dk-boot">Opening the deck…</p></div>
    <noscript><p class="dk-boot">The deck editor needs JavaScript.</p></noscript>

    <script>
        window.DECK_EDITOR = @js($config);
        window.DECK_ICONS = @js($icons);
        window.MEETLY_DECK_BRAND = @js($config['brand']);
        window.MEETLY_DECK_FONTS = @js($config['fonts']);
    </script>
    @foreach ($scripts as $script)
        <script src="{{ $v($script) }}"></script>
    @endforeach
</body>
</html>
