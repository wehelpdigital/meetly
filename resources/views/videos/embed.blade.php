{{-- The player alone (VideoPageController@embed, /embed/v/{token}), for an <iframe> on any website: the video fills the
     frame, its title shows at the top while it is paused, and links to its page on LemonJuice. Plain CSS (no app bundle),
     so it stays light on other people's pages. --}}
<!DOCTYPE html>
<html lang="en-PH">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    <style>
        html, body { margin: 0; height: 100%; background: #000; overflow: hidden; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        video { display: block; width: 100%; height: 100%; background: #000; object-fit: contain; }
        .title { position: absolute; top: 0; left: 0; right: 0; padding: 12px 14px 28px; color: #fff; font-size: 15px; font-weight: 700; text-decoration: none;
            background: linear-gradient(rgba(0, 0, 0, .65), transparent); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; transition: opacity .2s; }
        .title:hover { text-decoration: underline; }
        body.playing .title { opacity: 0; pointer-events: none; }
    </style>
</head>
<body>
    <video src="{{ $fileUrl }}" @if ($poster) poster="{{ $poster }}" @endif controls playsinline preload="metadata"
        onplay="document.body.classList.add('playing')" onpause="document.body.classList.remove('playing')">Your browser can’t play this video.</video>
    <a class="title" href="{{ $watchUrl }}" target="_blank" rel="noopener">{{ $title }}</a>
</body>
</html>
