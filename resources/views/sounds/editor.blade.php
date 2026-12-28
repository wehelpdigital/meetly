{{--
    The sound editor (SoundEditorController@show): a full-window page of its own, built by
    public/studio-app/js/sound-editor-ui.js inside #se. Sounds are opened from the person's computer,
    recorded from their microphone or made here, edited in the browser and saved back to the computer;
    the projects stay in this browser (IndexedDB). Only "Save to My sounds" uploads anything: the finished
    sound goes into the library (Studio.upload, source "sound") for the meeting room's sound board.

    The scripts are plain files, in this order: the shared Studio helpers (requests, the chunked upload,
    Mediabunny), the sound board's made sounds (meet-sfx.js, offered under Create), the sound maths
    (sound-dsp.js: effects, generators, decoding, encoding), the project and its playback and recording
    (sound-editor.js), then the page itself (sound-editor-ui.js starts it all).
--}}
@php
    $v = fn (string $path) => \App\Services\Media\MediaStorage::versioned($path);
    $scripts = [
        'studio-app/js/studio-core.js', 'meet-app/js/meet-sfx.js',
        'studio-app/js/sound-dsp.js', 'studio-app/js/sound-editor.js', 'studio-app/js/sound-editor-ui.js',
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
    <title>Sound editor · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.ico') }}" sizes="32x32">
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link href="https://fonts.bunny.net/css?family=outfit:400,500,600,700,800&display=swap" rel="stylesheet">{{-- LemonJuice.io type --}}
    <link rel="stylesheet" href="{{ $v('studio-app/css/sound-editor.css') }}">
    <script src="{{ $v('meet-app/js/meet-choices.js') }}" defer></script>{{-- every dropdown opens a window of its choices --}}
    {{-- the AAC encoder (for browsers without their own: Firefox, Safari) imports "./mediabunny.min.js": this sends it to the same versioned file, so both share one library --}}
    <script type="importmap">@json(['imports' => [asset('studio-app/vendor/mediabunny.min.js') => $v('studio-app/vendor/mediabunny.min.js')]], JSON_UNESCAPED_SLASHES)</script>
</head>
<body class="se-body">
    <div id="se"><p class="se-boot">Opening the sound editor…</p></div>
    <noscript><p class="se-boot">The sound editor needs JavaScript.</p></noscript>

    <script>
        window.SOUND_EDITOR = @js($config);
        window.SOUND_ICONS = @js($icons);
        window.Studio = {
            mediabunnyUrl: @js($v('studio-app/vendor/mediabunny.min.js')),
            aacEncoderUrl: @js($v('studio-app/vendor/mediabunny-aac-encoder.min.js')),
            csrfUrl: @js($config['csrfUrl']),
            routes: {
                uploadStart: @js($config['routes']['uploadStart']),
                uploadChunk: @js($config['routes']['uploadChunk']),
                uploadFinish: @js($config['routes']['uploadFinish']),
                uploadAbort: @js($config['routes']['uploadAbort']),
            },
        };
    </script>
    @foreach ($scripts as $script)
        <script src="{{ $v($script) }}"></script>
    @endforeach
</body>
</html>
