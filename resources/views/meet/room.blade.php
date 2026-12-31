{{-- The meeting room (/m/{code}, MeetRoomController@show): no login needed; the room's owner, signed in, is the host.
     window.MEET = $config. Everything live happens in public/meet-app/js (meet-core → meet-ui); the stage is drawn with
     the Studio compositor (public/studio-app/js). People are connected peer-to-peer (meet-rtc.js, up to 10). Webinars
     (audience, stage, raised hands) are meet-webinar.js + meet-webinar.css; their audience is connected to nobody and plays the broadcast
     (meet-watch.js) the owner's page makes (meet-cast.js, encoded by meet-encode.js), and meet-engine.js moves a guest
     between the two as they come up to the stage; the whiteboard (a picture on the stage everyone can draw on) is
     meet-board.js and files in the chat are meet-ui.js, both styled by meet-collab.css. The chat's emoji picker is
     meet-emoji.js (its data, meet-emoji-data.js, loads on first open); YouTube music and sounds are meet-youtube.js;
     presentations are meet-slides.js (vendor/pdfjs, loaded when a deck goes on stage) and the "only me" full-size
     view of a share or deck is meet-expand.js, both styled by meet-present.css; controlling someone's shared screen (they allow it,
     LemonJuice Remote Control does it on their Windows computer) is meet-remote.js; the mini window over other tabs is meet-pip.js; breakout rooms are meet-breakout.js and AI notes (each browser writes down its own speaker) meet-notes.js. A phone's screen over a USB cable is
     meet-phone.js (meet-adb.js talks to the phone; vendor/scrcpy is the helper it sends it). Picture (and the camera
     button before joining) saves a picture of the stage, the webinar's video or my camera (meet-snap.js). No Vite here: the page stands
     on its own (public/meet-app/css). --}}
@php
    use App\Services\Media\MediaStorage;
    $v = fn (string $path) => MediaStorage::versioned($path);
    $webinar = ($config['mode'] ?? 'meeting') === 'webinar';
    $jb = $config['joinBrand'] ?? null; // the host's brand on the join, waiting and goodbye screens
@endphp
<!DOCTYPE html>
<html lang="en-PH">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#0e0f0a">
    <title>{{ $config['title'] ?? 'Meeting' }} · LemonJuice.io</title>
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.ico') }}" sizes="32x32">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="{{ $fontsUrl }}" rel="stylesheet">
    <link href="https://fonts.bunny.net/css?family=outfit:400,500,600,700,800&display=swap" rel="stylesheet">{{-- LemonJuice.io type --}}
    @unless ($jb)
        <link rel="preload" href="{{ asset('fonts/lemon-milk/LEMONMILK-Bold.woff2') }}" as="font" type="font/woff2" crossorigin>{{-- the wordmark on the join screen (meet.css) --}}
    @endunless
    <link href="{{ $v('meet-app/vendor/boxicons/boxicons.min.css') }}" rel="stylesheet">
    <link href="{{ $v('meet-app/css/meet.css') }}" rel="stylesheet">
    <link href="{{ $v('meet-app/css/meet-webinar.css') }}" rel="stylesheet">
    <link href="{{ $v('meet-app/css/meet-studio.css') }}" rel="stylesheet">
    <link href="{{ $v('meet-app/css/meet-collab.css') }}" rel="stylesheet">
    <link href="{{ $v('meet-app/css/meet-emoji.css') }}" rel="stylesheet">
    <link href="{{ $v('meet-app/css/meet-present.css') }}" rel="stylesheet">
    <link href="{{ $v('meet-app/css/meet-polls.css') }}" rel="stylesheet">
    <meta name="meet-emoji-data" content="{{ $v('meet-app/js/meet-emoji-data.js') }}">{{-- the emoji picker's data, loaded on its first open --}}
    <meta name="meet-phone-server" content="{{ $v('meet-app/vendor/scrcpy/scrcpy-server-v5.1.jar') }}">{{-- sent to an Android phone to share its screen --}}
    <script src="{{ $v('meet-app/js/meet-choices.js') }}" defer></script>{{-- every dropdown opens a window of its choices --}}
    @if ($jb)
    <style>
        body.mt-body.mt-branded { background: radial-gradient(1100px 680px at 85% -15%, color-mix(in srgb, {{ $jb['primary'] }} 42%, transparent) 0%, transparent 60%), radial-gradient(800px 500px at -10% 110%, color-mix(in srgb, {{ $jb['accent'] }} 18%, transparent) 0%, transparent 60%), var(--mt-bg); }
        .mt-brand-top { display: inline-flex; align-items: center; gap: 10px; color: #fff; text-decoration: none; font-weight: 800; font-size: 19px; letter-spacing: -.02em; min-width: 0; }
        .mt-brand-top img { max-height: 40px; max-width: 180px; object-fit: contain; }
        .mt-brand-top span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .mt-branded .mt-pulse { background: color-mix(in srgb, {{ $jb['primary'] }} 24%, transparent); color: color-mix(in srgb, {{ $jb['primary'] }} 45%, #fff); }
        .mt-brand-chip { display: grid; place-items: center; width: 36px; height: 36px; border-radius: 11px; background: {{ $jb['primary'] }}; color: {{ $jb['primaryInk'] }}; font-size: 17px; flex: none; }
    </style>
    @endif
</head>
<body class="mt-body{{ $jb ? ' mt-branded' : '' }}">

{{-- 1. Before joining: check the camera and microphone, pick a background, type a name --}}
<section id="mtPre" class="mt-pre">
    <div class="mt-pre-top">
        @if ($jb)
            <span class="mt-brand-top">@if ($jb['logoUrl'])<img src="{{ $jb['logoUrl'] }}" alt="{{ $jb['name'] }}">@else<b class="mt-brand-chip">{{ mb_strtoupper(mb_substr($jb['name'], 0, 1)) }}</b>@endif<span>{{ $jb['name'] }}</span></span>
        @else
            <a href="{{ $config['homeUrl'] }}" class="mt-logo" aria-label="LemonJuice.io"><x-brand.mark /><span>LemonJuice<em>.io</em></span></a>
        @endif
        @if (! empty($config['roomsUrl']))
            <a href="{{ $config['roomsUrl'] }}" class="btn btn-outline-light btn-sm"><i class="bx bx-arrow-back"></i> My meetings</a>
        @endif
    </div>
    <div class="mt-pre-card">
        <div class="mt-pre-preview">
            <div class="mt-preview-box">
                <canvas id="mtPreview" width="640" height="360"></canvas>
                <div class="mt-preview-off" id="mtPreviewOff"><i class="bx bx-video-off"></i><span>Starting your camera…</span></div>
                <div class="mt-prep" role="status" hidden><i class="bx bx-loader-alt bx-spin"></i><b></b></div>
                <div class="mt-preview-bar">
                    <button type="button" class="mt-round" id="mtPreMic" title="Microphone" aria-label="Microphone on or off"><i class="bx bx-microphone"></i></button>
                    <button type="button" class="mt-round" id="mtPreCam" title="Camera" aria-label="Camera on or off"><i class="bx bx-video"></i></button>
                    <button type="button" class="mt-round" id="mtPreFlip" title="Front or back camera" aria-label="Switch between the front and back camera" hidden><i class="bx bx-refresh"></i></button>
                    <button type="button" class="mt-round" id="mtPreBg" title="Background" aria-label="Background"><i class="bx bx-image-alt"></i></button>
                    <button type="button" class="mt-round" id="mtPreLook" title="Beauty: smooth skin, brighten" aria-label="Beauty"><i class="bx bxs-magic-wand"></i></button>
                    <button type="button" class="mt-round" id="mtPreFx" title="Fun filters" aria-label="Fun filters"><i class="bx bx-happy-beaming"></i></button>
                    <button type="button" class="mt-round" id="mtPreSnap" title="Take a picture of yourself" aria-label="Take a picture of yourself"><i class="bx bx-camera"></i></button>
                    <div class="mt-meter" aria-hidden="true"><span id="mtPreMeter"></span></div>
                </div>
            </div>
            <div class="mt-pre-bgs" id="mtPreBgs" hidden></div>
            <div class="mt-pre-bgs" id="mtPreLooks" hidden></div>
            <div class="mt-pre-bgs" id="mtPreFxs" hidden></div>
            <div class="row g-2 mt-2">
                <div class="col-sm-6"><select class="form-select form-select-sm" id="mtPreMicSel" aria-label="Microphone"></select></div>
                <div class="col-sm-6"><select class="form-select form-select-sm" id="mtPreCamSel" aria-label="Camera"></select></div>
            </div>
        </div>
        <div class="mt-pre-form">
            <div class="mt-brandline" id="mtBrandLine"></div>
            <h1 class="mt-pre-title" id="mtPreTitle"></h1>
            <p class="mt-pre-desc" id="mtPreDesc"></p>
            <form id="mtJoinForm" autocomplete="on">
                <label class="form-label" for="mtName">Your name <span class="text-danger">*</span></label>
                <input class="form-control" id="mtName" name="name" maxlength="80" required placeholder="e.g. Ana Santos" autocomplete="name">
                <label class="form-label" for="mtHeadline">What you do <span class="mt-hint">(shown under your name on screen)</span></label>
                <input class="form-control" id="mtHeadline" name="headline" maxlength="120" placeholder="e.g. CTO, Acme Corp.">
                <div id="mtPassWrap" hidden>
                    <label class="form-label" for="mtPass">Passcode <span class="text-danger">*</span></label>
                    <input class="form-control" id="mtPass" name="passcode" maxlength="20" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="From your invite">
                </div>
                <label class="mt-pre-lobby form-check form-switch" id="mtPreLobbyWrap" hidden>
                    <input class="form-check-input" type="checkbox" id="mtPreLobby">
                    <span class="form-check-label"><strong>Waiting room</strong> <span class="mt-hint">guests wait until you let them in</span></span>
                </label>
                <button class="btn btn-primary btn-lg w-100" id="mtJoinBtn" type="submit"><i class="bx bx-log-in-circle"></i><span>Join now</span></button>
                <div class="mt-pre-note" id="mtPreNote"></div>
            </form>
            <div class="mt-pre-code">{{ $webinar ? 'Webinar' : 'Meeting' }} code <b>{{ $config['prettyCode'] }}</b></div>
        </div>
    </div>
</section>

{{-- 2. Waiting for the host --}}
<section id="mtLobby" class="mt-center" hidden>
    <div class="mt-center-card">
        <div class="mt-pulse"><i class="bx bx-time-five"></i></div>
        <h2>Waiting for the host to let you in…</h2>
        <p>You’ll join <strong id="mtLobbyTitle"></strong> as soon as the host admits you. Keep this tab open.</p>
        <button class="btn btn-outline-light btn-sm" id="mtLobbyLeave" type="button">Leave</button>
    </div>
</section>

{{-- 3. The meeting --}}
<section id="mtRoom" class="mt-room" hidden>
    <header class="mt-top">
        <div class="mt-top-left">
            <a href="{{ $config['homeUrl'] }}" class="mt-logo" target="_blank" rel="noopener" aria-label="LemonJuice.io (opens in a new tab)"><x-brand.mark /></a>
            <span class="mt-room-title" id="mtTitle"></span>
            <span class="mt-badge mt-rec" id="mtRecBadge" hidden><i class="bx bxs-circle"></i> REC <span id="mtRecTime"></span></span>
            <span class="mt-badge mt-live" id="mtLiveBadge" hidden><i class="bx bx-broadcast"></i> LIVE</span>
            <button type="button" class="mt-badge mt-lock" id="mtLockBadge" hidden title="Locked: nobody new can join" aria-label="Locked: nobody new can join"><i class="bx bxs-lock-alt"></i></button>
            <button type="button" class="mt-badge mt-notes-on" id="mtNotesBadge" hidden title="AI notes are on" aria-label="AI notes are on"><i class="bx bx-notepad"></i><span class="d-none d-md-inline"> Notes</span></button>
            <span class="mt-badge mt-net" id="mtNetBadge" hidden><i class="bx bx-wifi-off"></i> Reconnecting…</span>
        </div>
        <div class="mt-top-right">
            <span class="mt-clock" id="mtClock" title="Time in this meeting"></span>
            <button type="button" class="mt-chip mt-lobby-chip" id="mtLobbyChip" hidden title="Waiting room: guests wait until a host lets them in" aria-pressed="false"><i class="bx bx-door-open"></i><span class="d-none d-md-inline"> Waiting room</span> <b id="mtLobbyState">Off</b></button>
            <button type="button" class="mt-chip" id="mtPipBtn" hidden title="Mini window: keep seeing the meeting over your other tabs and apps" aria-pressed="false"><i class="bx bx-dock-top"></i><span class="d-none d-lg-inline"> Mini window</span></button>
            <button type="button" class="mt-chip" id="mtCopyLink" title="Copy the invite link"><i class="bx bx-link"></i><span class="d-none d-md-inline"> Invite</span></button>
            <button type="button" class="mt-chip" id="mtPeopleChip" title="People"><i class="bx bx-group"></i> <span id="mtCount">1</span></button>
        </div>
    </header>

    <div class="mt-limit" id="mtLimit" role="status" hidden></div>
    @unless ($webinar)
    <div class="mt-limit mt-break" id="mtBreakBar" role="status" aria-live="polite" hidden></div>
    @endunless
    @if ($webinar)
    <div class="mt-castbar" id="mtCastBar" role="status" hidden></div>
    @endif
    <div class="mt-knock" id="mtKnock" role="status" aria-live="polite" hidden></div>

    <main class="mt-main">
        <div class="mt-stage-wrap" id="mtStageWrap">
            <div class="mt-stage-box" id="mtStageBox">
                <canvas id="mtStage" aria-label="The meeting stage"></canvas>
                <div class="mt-prep" id="mtPrep" role="status" hidden><i class="bx bx-loader-alt bx-spin"></i><b></b><span>The others see you as you are until it is on.</span></div>
                <div class="mt-tilemenu dropdown-menu" id="mtTileMenu"></div>
                <div class="mt-boardbar" id="mtBoardBar" role="toolbar" aria-label="Whiteboard" hidden></div>
            </div>
        </div>
        <aside class="mt-side" id="mtSide" hidden>
            <div class="mt-side-head">
                <ul class="nav nav-pills mt-tabs" id="mtTabs">
                    <li class="nav-item"><button class="nav-link" data-tab="chat" type="button"><i class="bx bx-chat"></i> Chat <span class="mt-dot" id="mtChatDot" hidden></span></button></li>
                    <li class="nav-item"><button class="nav-link" data-tab="people" type="button"><i class="bx bx-group"></i> People <span class="badge bg-warning text-dark" id="mtWaitBadge" hidden></span></button></li>
                    <li class="nav-item mt-host-only"><button class="nav-link" data-tab="studio" type="button"><i class="bx bx-slider-alt"></i> Studio</button></li>
                    @unless ($webinar)
                        <li class="nav-item" hidden><button class="nav-link" data-tab="rooms" type="button"><i class="bx bx-grid-alt"></i> Rooms</button></li>
                    @endunless
                    <li class="nav-item mt-notes-tab" hidden><button class="nav-link" data-tab="notes" type="button"><i class="bx bx-notepad"></i> Notes</button></li>
                    @if (! empty($config['comments']))
                        <li class="nav-item mt-host-only"><button class="nav-link" data-tab="comments" type="button"><i class="bx bx-comment-detail"></i> Comments <span class="badge bg-danger" id="mtCmCount" hidden></span></button></li>
                    @endif
                    <li class="nav-item"><button class="nav-link" data-tab="me" type="button"><i class="bx bx-user-circle"></i> Me</button></li>
                </ul>
                <button type="button" class="btn-close" id="mtSideClose" aria-label="Close the panel"></button>
            </div>
            <div class="mt-side-body">
                <div class="mt-pane" data-pane="chat">
                    <div class="mt-chat" id="mtChatList" aria-live="polite"></div>
                    <div class="mt-upload" id="mtUpload" role="status" hidden></div>
                    <div class="mt-chat-to" id="mtChatToRow" hidden>
                        <i class="bx bx-lock-alt" aria-hidden="true"></i>
                        <label for="mtChatTo">To</label>
                        <select class="form-select form-select-sm" id="mtChatTo"><option value="">Everyone</option></select>
                    </div>
                    <form class="mt-chat-form" id="mtChatForm">
                        <label class="btn btn-outline-light mt-attach" id="mtAttach" title="Share a file (up to 25 MB)" aria-label="Share a file"><i class="bx bx-paperclip"></i><input type="file" id="mtFileInput" class="mt-visually-hidden" tabindex="-1"></label>
                        <button type="button" class="btn btn-outline-light mt-emoji-btn" id="mtEmojiBtn" title="Emoji" aria-label="Add an emoji" aria-haspopup="dialog" aria-expanded="false"><i class="bx bx-smile"></i></button>
                        <input class="form-control" id="mtChatInput" maxlength="2000" placeholder="Message everyone" autocomplete="off" aria-label="Message">
                        <button class="btn btn-primary" type="submit" title="Send" aria-label="Send"><i class="bx bx-send"></i></button>
                    </form>
                </div>
                <div class="mt-pane" data-pane="people"><div id="mtPeople"></div></div>
                <div class="mt-pane" data-pane="studio"><div id="mtStudio"></div></div>
                @unless ($webinar)
                    <div class="mt-pane" data-pane="rooms"><div id="mtRooms" class="mt-bo"></div></div>
                @endunless
                <div class="mt-pane" data-pane="notes"><div id="mtNotes" class="mt-notes"></div></div>
                @if (! empty($config['comments']))
                    <div class="mt-pane mt-pane-comments" data-pane="comments"><div id="mtComments" class="mt-comments"></div></div>
                @endif
                <div class="mt-pane" data-pane="me"><div id="mtMe"></div></div>
            </div>
        </aside>
    </main>

    <footer class="mt-bar">
        <div class="mt-bar-group">
            <button type="button" class="mt-btn" id="mtMic" title="Microphone (M)" aria-label="Microphone"><i class="bx bx-microphone"></i><span>Mic</span></button>
            <button type="button" class="mt-btn" id="mtCam" title="Camera (V)" aria-label="Camera"><i class="bx bx-video"></i><span>Camera</span></button>
            <button type="button" class="mt-btn" id="mtFlip" title="Front or back camera" aria-label="Switch camera" hidden><i class="bx bx-refresh"></i><span>Flip</span></button>
            <button type="button" class="mt-btn" id="mtBgBtn" title="Background and beauty" aria-label="Background"><i class="bx bx-image-alt"></i><span>Background</span></button>
            <button type="button" class="mt-btn" id="mtFxBtn" title="Fun filters: hats, glasses, animals and more" aria-label="Fun filters"><i class="bx bx-happy-beaming"></i><span>Filters</span></button>
        </div>
        <div class="mt-bar-group">
            <button type="button" class="mt-btn" id="mtShare" title="Share a screen, window or tab" aria-label="Share your screen"><i class="bx bx-desktop"></i><span>Share</span></button>
            <button type="button" class="mt-btn" id="mtBoardBtn" title="Whiteboard: draw together on the stage" aria-label="Whiteboard"><i class="bx bx-chalkboard"></i><span>Board</span></button>
            <div class="dropup">
                <button type="button" class="mt-btn" id="mtReactBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" title="Reactions" aria-label="Reactions" aria-expanded="false"><i class="bx bx-happy-alt"></i><span>React</span></button>
                <div class="dropdown-menu mt-react-menu" id="mtReactMenu"></div>
            </div>
            <button type="button" class="mt-btn" id="mtHand" title="Raise hand (H)" aria-label="Raise your hand"><i class="bx bxs-hand"></i><span>Hand</span></button>
            <button type="button" class="mt-btn" id="mtSnapBtn" title="Take a picture of the screen (P)" aria-label="Take a picture"><i class="bx bx-camera"></i><span>Picture</span></button>
            <div class="dropup mt-sfx-quick">
                <button type="button" class="mt-btn" id="mtSfxBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" title="Sound effects" aria-label="Sound effects" aria-expanded="false"><i class="bx bx-music"></i><span>Sounds</span></button>
                <div class="dropdown-menu mt-sfx-menu" id="mtSfxMenu"></div>
            </div>
            <button type="button" class="mt-btn mt-recbtn" id="mtRecBtn" title="Record this meeting" aria-label="Record"><i class="bx bx-radio-circle-marked"></i><span>Record</span></button>
            <button type="button" class="mt-btn mt-livebtn" id="mtLiveBtn" title="Go live on Facebook, YouTube, TikTok and more" aria-label="Go live"><i class="bx bx-broadcast"></i><span>Go live</span></button>
        </div>
        <div class="mt-bar-group">
            <button type="button" class="mt-btn" id="mtChatBtn" title="Chat" aria-label="Chat"><i class="bx bx-chat"></i><span>Chat</span><em class="mt-count" id="mtChatCount" hidden></em></button>
            <button type="button" class="mt-btn" id="mtPeopleBtn" title="People" aria-label="People"><i class="bx bx-group"></i><span>People</span><em class="mt-count" id="mtWaitCount" hidden></em></button>
            <button type="button" class="mt-btn mt-host-only" id="mtStudioBtn" title="Studio: layouts, effects, sounds, music, text, recording" aria-label="Studio"><i class="bx bx-slider-alt"></i><span>Studio</span></button>
            @unless ($webinar)
                <button type="button" class="mt-btn" id="mtRoomsBtn" hidden title="Breakout rooms: split the meeting into small groups" aria-label="Breakout rooms"><i class="bx bx-grid-alt"></i><span>Rooms</span></button>
            @endunless
            <div class="dropup">
                <button type="button" class="mt-btn mt-leave" id="mtLeave" title="Leave" aria-label="Leave the meeting"><i class="bx bx-phone-off"></i><span>Leave</span></button>
                <div class="dropdown-menu dropdown-menu-end" id="mtLeaveMenu">
                    <button class="dropdown-item" type="button" data-leave="me"><i class="bx bx-exit me-2"></i>Leave the {{ $webinar ? 'webinar' : 'meeting' }}</button>
                    <button class="dropdown-item text-danger" type="button" data-leave="all"><i class="bx bx-power-off me-2"></i>End the {{ $webinar ? 'webinar' : 'meeting' }} for everyone</button>
                </div>
            </div>
        </div>
    </footer>
</section>

{{-- 4. Left, ended, removed --}}
<section id="mtEnd" class="mt-center" hidden>
    <div class="mt-center-card">
        {{-- the host's pick in Settings > Brand (JoinBrand::goodbye): their logo or an icon; else the door --}}
        @if ($goodbye['logoUrl'] ?? null)
            <div class="mt-end-logo"><img src="{{ $goodbye['logoUrl'] }}" alt="{{ $goodbye['name'] }}"></div>
        @elseif ($goodbye['icon'] ?? null)
            <div class="mt-pulse mt-pulse-quiet mt-end-icon" data-goodbye="{{ $goodbye['icon'] }}"><x-dynamic-component :component="'lucide-'.$goodbye['icon']" aria-hidden="true" /></div>
        @else
            <div class="mt-pulse mt-pulse-quiet"><i class="bx bx-door-open"></i></div>
        @endif
        <h2 id="mtEndTitle">You left the meeting</h2>
        <p id="mtEndText"></p>
        <div class="d-flex gap-2 justify-content-center flex-wrap">
            <button class="btn btn-primary" id="mtRejoin" type="button"><i class="bx bx-revision"></i>Rejoin</button>
            <a class="btn btn-primary" id="mtEndUpgrade" href="#" target="_blank" rel="noopener" hidden><i class="bx bx-rocket"></i>See the plans</a>
            <a class="btn btn-outline-light" id="mtEndRecordings" href="#" hidden><i class="bx bx-movie-play"></i>Recordings</a>
            <a class="btn btn-outline-light" id="mtEndRooms" href="#" hidden><i class="bx bx-video"></i>My meetings</a>
        </div>
        <div id="mtEndSaving" class="mt-end-saving" hidden></div>
        <div id="mtEndCloud" class="mt-end-saving mt-cloud-list" hidden></div>
        <p class="mt-end-brand">Meetings by <a href="{{ $config['homeUrl'] }}" target="_blank" rel="noopener">LemonJuice.io</a></p>
    </div>
</section>

{{-- Change a name (mine, or a host renaming someone) --}}
<div class="modal fade" id="mtRenameModal" tabindex="-1" aria-hidden="true" aria-labelledby="mtRenameTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content mt-modal" id="mtRenameForm" autocomplete="off">
            <div class="modal-header">
                <h5 class="modal-title" id="mtRenameTitle">Change your name</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="mtRenamePeer">
                <label class="form-label" for="mtRenameName">Name <span class="text-danger">*</span></label>
                <input class="form-control mb-3" id="mtRenameName" maxlength="80" required>
                <label class="form-label" for="mtRenameHeadline">What they do <span class="mt-hint">(shown under the name on screen)</span></label>
                <input class="form-control" id="mtRenameHeadline" maxlength="120" placeholder="e.g. CTO, Acme Corp.">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="mtRenameSave"><i class="bx bx-check"></i>Save</button>
            </div>
        </form>
    </div>
</div>

<div class="mt-unlock" id="mtUnlock" hidden><button type="button" class="btn btn-primary btn-lg"><i class="bx bx-volume-full"></i>Tap to turn on sound</button></div>

<script>window.MEET = @json($config);</script>
@foreach (['studio-core', 'studio-render', 'studio-fx', 'studio-stickers', 'studio-decor', 'studio-fun', 'studio-calendar', 'studio-occasions'] as $file)
<script src="{{ $v('studio-app/js/' . $file . '.js') }}"></script>
@endforeach
{{-- decks made in Meetly: their slides are drawn on the stage by deck-render.js (meet-decks.js) --}}
<script src="{{ $v('deck-app/js/deck-render.js') }}"></script>
@foreach (array_merge(['meet-core', 'meet-vision', 'meet-sfx', 'meet-backgrounds', 'meet-filters', 'meet-beauty', 'meet-media', 'meet-youtube', 'meet-mixer', 'meet-rtc', 'meet-engine', 'meet-stage', 'meet-scenes', 'meet-bumpers', 'meet-sponsors', 'meet-cta', 'meet-onscreen', 'meet-products', 'meet-comments', 'meet-recorder', 'meet-encode', 'meet-live', 'meet-snap', 'meet-ui', 'meet-cloud', 'meet-studio', 'meet-webinar', 'meet-board', 'meet-arrange', 'meet-emoji', 'meet-slides', 'meet-decks', 'meet-expand', 'meet-remote', 'meet-pip', 'meet-breakout', 'meet-localai', 'meet-notes', 'meet-adb', 'meet-phone', 'meet-links', 'meet-reel', 'meet-ink', 'meet-polls'], $webinar ? ['meet-cast', 'meet-watch', 'meet-replay', 'meet-autopilot'] : []) as $file)
<script src="{{ $v('meet-app/js/' . $file . '.js') }}"></script>
@endforeach
</body>
</html>
