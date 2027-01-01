{{--
    The video editor (VideoEditorController@show): a full-window page of its
    own, built by public/studio-app/js/studio-editor-ui.js inside #ed. Videos
    are opened from the person's computer, edited in the browser and saved back
    to that computer; nothing is uploaded to Meetly unless the person puts the
    saved video online (meet-online.js).

    The scripts are plain files, in this order: the compositor the meeting
    room's Studio uses too, the editor's own layers and promo cards
    (studio-callouts.js: Sponsored by, Subscribe, comments, moving words…),
    files, sound and export,
    then the editor itself (studio-voice.js records a voice over the video;
    studio-parts.js cuts it into parts with bumpers; studio-aiclips.js lets the
    AI pick clips for Shorts and Reels, hearing the words on the computer in a
    worker, studio-whisper.js, with Transformers.js from jsDelivr;
    studio-convert.js, shared with the Video converter page, and
    studio-editor-convert.js make a video smaller or change its format;
    studio-axis.js sends a finished video into DS AXIS Studio and schedules
    it there, for LemonJuice admins; studio-reframe.js finds the people's
    boxes and studio-autoframe.js reframes clips with everyone in view;
    studio-editor-ui.js starts it all). meet-snap.js gives
    Take a picture its flash.
--}}
@php
    $v = fn (string $path) => \App\Services\Media\MediaStorage::versioned($path);
    $scripts = [
        'studio-app/js/studio-core.js', 'studio-app/js/studio-render.js', 'studio-app/js/studio-fx.js', 'studio-app/js/studio-stickers.js',
        'studio-app/js/studio-decor.js', 'studio-app/js/studio-fun.js', 'studio-app/js/studio-calendar.js', 'studio-app/js/studio-occasions.js', 'studio-app/js/studio-grade.js',
        'studio-app/js/studio-layers.js', 'studio-app/js/studio-callouts.js', 'studio-app/js/studio-media.js', 'studio-app/js/studio-sound.js', 'studio-app/js/studio-export.js',
        'studio-app/js/studio-beats.js', 'meet-app/js/meet-cloud.js', 'meet-app/js/meet-online.js', 'meet-app/js/meet-snap.js', 'studio-app/js/studio-editor.js', 'studio-app/js/studio-timeline.js',
        'studio-app/js/studio-voice.js', 'studio-app/js/studio-panels.js', 'studio-app/js/studio-inspector.js',
        // decks made in Meetly, as layers: the slide drawing, then the layer itself
        'deck-app/js/deck-render.js', 'studio-app/js/studio-decks.js',
        // Auto cut: parts at pauses, with bumpers, each saved as a video of its own
        'studio-app/js/studio-parts.js',
        // AI clips: the AI picks the moments that work as Shorts and Reels (the words heard in studio-whisper.js);
        // meet-localai.js asks the AI on the person's computer when that is how their AI runs (Settings › AI)
        'meet-app/js/meet-localai.js', 'studio-app/js/studio-aiclips.js',
        // Auto reframe: everyone in view in another shape (the finder, then its window and a clip's settings)
        'studio-app/js/studio-reframe.js', 'studio-app/js/studio-autoframe.js',
        // Convert & optimize: the converter the Video converter page uses, in a window of the editor
        'studio-app/js/studio-convert.js', 'studio-app/js/studio-editor-convert.js',
        // LemonJuice admins: Schedule in DS AXIS (the finished video into DS AXIS Studio, scheduled there)
        'studio-app/js/studio-axis.js',
        'studio-app/js/studio-editor-ui.js',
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
    <title>Video editor · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.ico') }}" sizes="32x32">
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link rel="stylesheet" href="{{ $fontsUrl }}">
    <link href="https://fonts.bunny.net/css?family=outfit:400,500,600,700,800&display=swap" rel="stylesheet">{{-- LemonJuice.io type --}}
    <link rel="stylesheet" href="{{ $v('studio-app/css/studio-editor.css') }}">
    <link rel="stylesheet" href="{{ $v('studio-app/css/studio-decks.css') }}">
    <script src="{{ $v('meet-app/js/meet-choices.js') }}" defer></script>{{-- every dropdown opens a window of its choices --}}
    {{-- the AAC encoder (for browsers without their own: Firefox, Safari) imports "./mediabunny.min.js": this sends it to the same versioned file, so both share one library --}}
    <script type="importmap">@json(['imports' => [asset('studio-app/vendor/mediabunny.min.js') => $v('studio-app/vendor/mediabunny.min.js')]], JSON_UNESCAPED_SLASHES)</script>
</head>
<body class="ed-body">
    <div id="ed"><p class="ed-boot">Opening the video editor…</p></div>
    <noscript><p class="ed-boot">The video editor needs JavaScript.</p></noscript>

    <script>
        window.STUDIO_EDITOR = @js($config);
        window.MEETLY_DECK_FONTS = @js($config['fonts']);
        window.STUDIO_ICONS = @js($icons);
        window.Studio = {
            mediabunnyUrl: @js($v('studio-app/vendor/mediabunny.min.js')),
            aacEncoderUrl: @js($v('studio-app/vendor/mediabunny-aac-encoder.min.js')),
            whisperUrl: @js($v('studio-app/js/studio-whisper.js')),
            transformersUrl: @js(\App\Services\Ai\AiClipFinder::LISTENER_LIBRARY),
        };
    </script>
    @foreach ($scripts as $script)
        <script src="{{ $v($script) }}"></script>
    @endforeach
</body>
</html>
