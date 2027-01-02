<x-layouts.marketing
    title="Privacy Policy · LemonJuice.io"
    description="How LemonJuice.io collects, uses and protects your information: your account, meetings, recordings and GCash or PayPal payments. Plain language."
    :canonical="route('privacy')"
    :schema="$schema">

    <x-marketing.legal title="Privacy policy" crumb="Privacy" :updated="$updated"
        lead="This policy explains what information LemonJuice.io collects, why, and the choices you have. We have tried to keep it short and in plain language."
        :toc="['who' => 'Who we are', 'collect' => 'What we collect', 'use' => 'How we use it', 'recordings' => 'Recordings', 'streaming' => 'Live streaming', 'calendar' => 'Google Calendar', 'contacts' => 'Hosts’ contacts', 'share' => 'Who we share it with', 'keep' => 'How long we keep it', 'rights' => 'Your rights', 'cookies' => 'Cookies', 'security' => 'Security', 'children' => 'Children', 'changes' => 'Changes', 'contact' => 'Contact']">

        <h2 id="who">Who we are</h2>
        <p>LemonJuice.io is a video meeting service operated by <strong>Dragon Scale Web Company</strong> in the Philippines ("we", "us"). We are responsible for the personal information described here. We handle it in line with the Philippine Data Privacy Act of 2012 (Republic Act No. 10173).</p>

        <h2 id="collect">What we collect</h2>
        <h3>Information you give us</h3>
        <ul>
            <li><strong>Account details:</strong> your name, e-mail address, password (stored only as a secure hash) and, if you add them, a phone number, a profile picture and brand settings such as a logo.</li>
            <li><strong>Payment details:</strong> when you pay with GCash, the receipt you upload, the reference number, and the sender's number and name. When you pay with PayPal, PayPal tells us whether the payment went through. We never see or store your card or PayPal password.</li>
            <li><strong>Platforms you connect for live streaming</strong> (only if you use it): the ID and secret of your own Facebook app or Google project, the access Facebook or Google then gives LemonJuice.io, the names, pictures and IDs of the Pages or channels you allow, and stream keys you paste.</li>
            <li><strong>Messages to us:</strong> what you write when you contact support, and your e-mail address so we can reply.</li>
        </ul>
        <h3>Information created when you use LemonJuice.io</h3>
        <ul>
            <li><strong>Meetings:</strong> meeting titles, times, how long they ran, how many people joined and the type of room used. Guests may enter a display name when they join.</li>
            <li><strong>Recordings:</strong> a short note of each recording the host makes, such as its title, meeting, date and length. The video itself stays on the host's computer (see below).</li>
            <li><strong>Live streams:</strong> the title, description, time and platforms of each live video you start, and how each one went. The video itself does not pass through our servers (see below).</li>
            <li><strong>Your library:</strong> pictures, videos, music, logos and slides you upload for the Studio, and files people share in your meetings' chat.</li>
            <li><strong>Your contacts:</strong> the people of your meetings, webinars and booking pages, and how they took part (see <a href="#contacts">Hosts’ contacts</a>).</li>
            <li><strong>Usage and device data:</strong> pages you visit in the app, your browser and device type, IP address, and logs that help us keep the service secure and working.</li>
        </ul>
        <p>Live audio and video in a meeting travel between participants' browsers, or through our relay servers on difficult networks. A webinar reaches its audience through our file storage: the host's browser puts the video there in pieces of a few seconds, each one is deleted some minutes after it was shown, and everything is deleted after the webinar. We do not record or keep your meetings. Only the host can record, in their own browser (see below).</p>

        <h2 id="use">How we use it</h2>
        <ul>
            <li>To run LemonJuice.io: create your account, host your meetings, store your library and apply your plan.</li>
            <li>To process payments and keep billing records, including checking GCash receipts.</li>
            <li>To answer your questions and send important service messages (for example, about your account or a payment).</li>
            <li>To keep LemonJuice.io safe: preventing abuse, fraud and spam, and fixing problems.</li>
            <li>To improve LemonJuice.io using overall usage figures.</li>
        </ul>
        <p>We do not sell your personal information, and we do not use your meetings or files to advertise to you.</p>

        <h2 id="recordings">Recordings</h2>
        <p>Recordings are made in the host's browser and saved on the host's own computer, in a folder they choose (browsers that cannot save to a folder download the file instead). LemonJuice.io does not upload recordings to its servers, keep a copy or send them to anyone. It keeps only a short note of each one (such as its title, meeting, date and length) in the host's account, so the Recordings page can list it.</p>
        <p>A host can also connect their own Google Drive or Dropbox (Settings › Recordings). The host's browser then sends a copy of each recording there, straight from their computer: it does not pass through our servers. For this we keep, encrypted, LemonJuice.io's access to that Google Drive or Dropbox, which reaches only the files LemonJuice.io saves there (Google Drive) or LemonJuice.io's own folder (Dropbox), along with the account's name and e-mail address and each copy's file name and link. The host can switch saving off or disconnect at any time; copies already saved stay in their Google Drive or Dropbox, under Google's or Dropbox's own terms and privacy policy.</p>
        <p>The video editor works the same way. It opens videos from the person's own computer or phone, edits them in the browser and saves the finished video back to that device; nothing is uploaded to LemonJuice.io. An unfinished edit is kept in that browser, on that device only. If the person chooses, their browser sends a finished video to their connected Google Drive or Dropbox, as described above.</p>
        <p id="ai-clips">On paid plans, <strong>AI clips</strong> in the video editor finds the moments of a video that work as short clips, and the AI can write each clip's caption and hashtags. What is said is turned into words on the person's own computer; the sound and the video stay there. Only those words, with their times, and a few small pictures of the video (one every 30 seconds) go to the AI, with the clips' titles and captions when captions are written. The person chooses who does that work, in Settings › AI: LemonJuice's AI, which sends them through LemonJuice.io to an AI provider, Anthropic (Claude) or Google (Gemini); their own Claude or Gemini key, which sends them the same way under their own account with that provider; or an AI app on their own computer (Ollama or LM Studio), which gets the words only, so nothing goes to an AI provider. A saved key is kept encrypted, used only for that person's own AI work, and can be removed at any time. LemonJuice.io keeps no copy of the words or pictures, only how many AI credits were used. The AI providers handle them under their own terms for business customers and may keep them for a limited time for safety. The program that hears the words is downloaded once into the person's browser from Hugging Face, and the software that runs it from jsDelivr, a public service that delivers open-source software.</p>
        <p id="ai-notes">On paid plans, a host can turn on <strong>AI notes</strong> in a meeting or webinar. Everyone in it is told, and anyone can leave themselves out. While the notes are on and a person's microphone is on, their own browser turns what they say into words with the browser's speech recognition; in Chrome, Edge and Safari this is done by the browser maker's speech service (Google, Microsoft or Apple), under that company's own terms and privacy policy. The words, with the speaker's name and the time, are kept in the owner's account with that meeting, so the host can make the notes and read, download or delete what was said. The notes are made by the AI the owner chose in Settings › AI, the same way as for AI clips: LemonJuice's AI (Anthropic or Google), their own key, or an AI app on their own computer. The words and the notes stay until the owner deletes them on the meeting's page or deletes their account.</p>
        <p>Recordings that were uploaded to LemonJuice.io before recordings stayed on the host's computer remain private in the owner's library until the owner deletes them. Hosts must tell participants when a meeting is being recorded and get any consent the law requires.</p>

        <h2 id="streaming">Live streaming to other platforms</h2>
        <p>A host can send a meeting live to platforms they choose, such as Facebook, YouTube or TikTok. LemonJuice Streamer, an app on the host's own Windows computer, sends the video straight from that computer to the platform. It does not pass through our servers and we keep no copy. Everyone in the meeting sees a “Live” sign while it runs. What is shown live, and what the platform does with it, then follows that platform's own terms and privacy policy.</p>
        <p>We use your access to a Page or channel only to list it, start the live video you ask for and end it. We keep it, your app's secret and your stream keys encrypted, never show them again after you save them, and send a live video's stream key only to LemonJuice.io Streamer on the computer you connected. Our use of information received from Google APIs follows the <a href="https://developers.google.com/terms/api-services-user-data-policy" target="_blank" rel="noopener">Google API Services User Data Policy</a>, including its Limited Use requirements. LemonJuice.io Streamer gives us the computer's name and whether it is ready, and nothing else about the computer.</p>

        <h2 id="calendar">Google Calendar</h2>
        <p>A host can connect their Google Calendar to their booking pages. LemonJuice.io then asks Google when that calendar is busy, so the booking pages don't offer those times; it gets only the busy and free times, never what the events are. If the host allows it, LemonJuice.io also adds each new booking to their main calendar as an event (the booker's name and e-mail, their notes and the join link) and takes it off when the booking is cancelled; no invitation is sent from Google. We keep LemonJuice.io's access to that calendar encrypted, with the Google account's e-mail address, and use it only for the host's own booking pages. The host can disconnect at any time, in Bookings or at their Google account; events already added stay in their calendar. Our use of information received from Google APIs follows the <a href="https://developers.google.com/terms/api-services-user-data-policy" target="_blank" rel="noopener">Google API Services User Data Policy</a>, including its Limited Use requirements.</p>

        <h2 id="contacts">Hosts’ contacts</h2>
        <p>A host can keep the people of their meetings, webinars and booking pages as contacts. Unless the host turns it off for a meeting, LemonJuice.io saves, in that host's account, the name, e-mail address and phone number of everyone who fills in its join form or books a time, their answers to the host's questions, and the tags the host chose. Someone signed in to LemonJuice.io who joins another host's meeting is told on the join screen that their name and e-mail go to that host's contacts, and can join without sharing them. Guests who give no e-mail address are not saved.</p>
        <p>For these people, LemonJuice.io also keeps how they took part: when they registered, when they came in and left each time, how much of a pre-recorded webinar they watched, which products they clicked or asked for by code, their poll answers, the questions they asked the host, how many chat messages they sent (not what they wrote), raised hands, certificates and bookings. Hosts can also add contacts by hand or from a spreadsheet.</p>
        <p>The host decides why and how these contacts are used, and is responsible for them toward those people, including telling them and getting any consent the law requires. LemonJuice.io processes them on the host's behalf, only to provide this feature, and never uses them for its own purposes or shares them with other hosts. A host can change or delete any contact at any time, and deleting the account deletes all of its contacts. Someone who wants their information changed or removed from a host's contacts should ask that host; we will help the host with such requests.</p>

        <h2 id="share">Who we share it with</h2>
        <p>We share information only as needed to run LemonJuice.io, with service providers who work for us under agreements to protect it:</p>
        <ul>
            <li>cloud hosting and file storage providers, where your account and library are kept;</li>
            <li>network relay providers, for connections behind strict firewalls;</li>
            <li>PayPal, when you choose to pay with PayPal;</li>
            <li>e-mail delivery providers, for account and support e-mails;</li>
            <li>Anthropic and Google, only when you use AI clips in the video editor or AI notes in a meeting with LemonJuice's AI or your own key: the words said in that video and a few small pictures of it, or the words said in that meeting, as described under Recordings.</li>
        </ul>
        <p>When you go live on another platform, the title, description and video go to that platform because you asked for it.</p>
        <p>Payments, plans and support tickets are managed in our company's own admin system, which is operated by Dragon Scale Web Company. We may also disclose information if the law requires it, or to protect the rights and safety of our users and the public.</p>

        <h2 id="keep">How long we keep it</h2>
        <p>We keep your account information for as long as your account is open. Files in your library, and the notes about your recordings, stay until you delete them or delete your account. Recordings saved on your computer are yours to keep or delete; we have no access to them. A Google Drive or Dropbox you connect for recordings stays connected until you disconnect it or delete your account. Platforms you connect for live streaming, and stream keys, stay until you remove them in Settings or delete your account. Your contacts, and what they did in your meetings, stay until you delete them or delete your account. What was said while AI notes were on, and the notes, stay until the owner deletes them or deletes their account. A Google Calendar connected for booking pages stays connected until the host disconnects it or deletes their account; the busy times read from it are kept for a few minutes only. Payment records are kept for as long as accounting and tax rules require. Server logs are kept for a limited time for security.</p>

        <h2 id="rights">Your rights</h2>
        <p>Under the Data Privacy Act you may ask to be informed about, access, correct or delete your personal information, object to certain processing, and get a copy of your data. You can update most details yourself in Settings and delete your account there at any time. For anything else, contact us. You may also file a complaint with the National Privacy Commission.</p>

        <h2 id="cookies">Cookies</h2>
        <p>LemonJuice.io uses a small number of cookies that are needed for the site to work: to keep you signed in, to protect forms against misuse, and to remember simple preferences. We do not use advertising cookies.</p>

        <h2 id="security">Security</h2>
        <p>We use encrypted connections (HTTPS) across the site and the meeting room, store passwords only as secure hashes, and limit who on our team can access personal information. No service can promise perfect security, so please use a strong, unique password and keep it to yourself.</p>

        <h2 id="children">Children</h2>
        <p>LemonJuice.io accounts are for people aged 18 and over, or younger people with the permission and supervision of a parent, guardian or school. Students may join meetings as guests when their teacher or school invites them.</p>

        <h2 id="changes">Changes</h2>
        <p>We may update this policy as LemonJuice.io grows. If the changes are significant, we will let you know in the app or by e-mail before they take effect. The date at the top shows the latest version.</p>

        <h2 id="contact">Contact</h2>
        <p>Questions or requests about your privacy? E-mail <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or use our <a href="{{ route('contact') }}">contact form</a>.</p>
    </x-marketing.legal>
</x-layouts.marketing>
