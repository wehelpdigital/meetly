<x-layouts.marketing
    title="Privacy Policy · Meetly"
    description="How Meetly collects, uses and protects your information: your account, meetings, recordings, transcripts and GCash or PayPal payments. Plain language."
    :canonical="route('privacy')"
    :schema="$schema">

    <x-marketing.legal title="Privacy policy" crumb="Privacy" :updated="$updated"
        lead="This policy explains what information Meetly collects, why, and the choices you have. We have tried to keep it short and in plain language."
        :toc="['who' => 'Who we are', 'collect' => 'What we collect', 'use' => 'How we use it', 'recordings' => 'Recordings & transcripts', 'share' => 'Who we share it with', 'keep' => 'How long we keep it', 'rights' => 'Your rights', 'cookies' => 'Cookies', 'security' => 'Security', 'children' => 'Children', 'changes' => 'Changes', 'contact' => 'Contact']">

        <h2 id="who">Who we are</h2>
        <p>Meetly is a video meeting service operated by <strong>Dragon Scale Web Company</strong> in the Philippines ("we", "us"). We are responsible for the personal information described here. We handle it in line with the Philippine Data Privacy Act of 2012 (Republic Act No. 10173).</p>

        <h2 id="collect">What we collect</h2>
        <h3>Information you give us</h3>
        <ul>
            <li><strong>Account details:</strong> your name, e-mail address, password (stored only as a secure hash) and, if you add them, a phone number, a profile picture and brand settings such as a logo.</li>
            <li><strong>Payment details:</strong> when you pay with GCash, the receipt you upload, the reference number, and the sender's number and name. When you pay with PayPal, PayPal tells us whether the payment went through. We never see or store your card or PayPal password.</li>
            <li><strong>Messages to us:</strong> what you write when you contact support, and your e-mail address so we can reply.</li>
        </ul>
        <h3>Information created when you use Meetly</h3>
        <ul>
            <li><strong>Meetings:</strong> meeting titles, times, how long they ran, how many people joined and the type of room used. Guests may enter a display name when they join.</li>
            <li><strong>Recordings and edits:</strong> recordings you make, edited copies, clips and their transcripts (see below).</li>
            <li><strong>Usage and device data:</strong> pages you visit in the app, your browser and device type, IP address, and logs that help us keep the service secure and working.</li>
        </ul>
        <p>Live audio and video in a meeting travel between participants' browsers, or through our media and relay servers for large rooms and difficult networks. We do not record or keep meetings unless the host presses record.</p>

        <h2 id="use">How we use it</h2>
        <ul>
            <li>To run Meetly: create your account, host your meetings, store your library and apply your plan.</li>
            <li>To process payments and keep billing records, including checking GCash receipts.</li>
            <li>To provide AI features you use, such as transcripts and highlight clips.</li>
            <li>To answer your questions and send important service messages (for example, about your account or a payment).</li>
            <li>To keep Meetly safe: preventing abuse, fraud and spam, and fixing problems.</li>
            <li>To improve Meetly using overall usage figures.</li>
        </ul>
        <p>We do not sell your personal information, and we do not use your recordings to advertise to you.</p>

        <h2 id="recordings">Recordings & transcripts</h2>
        <p>Recordings are made in the host's browser and saved on the host's own computer, in a folder they choose. Meetly does not upload or keep a copy of new recordings; it keeps only a note of each one (its title, date and length) in the account. Recordings uploaded to the Meetly library before are private: only the account owner can see them, until the owner chooses to share a recording or clip through a share page or link. Anyone with that link can then watch it, so share carefully.</p>
        <p>When you ask for a transcript or AI clips, the recording's audio and the transcript are sent to an AI provider to be processed, and the results are saved in your library. Hosts must tell participants when a meeting is being recorded and get any consent the law requires.</p>

        <h2 id="share">Who we share it with</h2>
        <p>We share information only as needed to run Meetly, with service providers who work for us under agreements to protect it:</p>
        <ul>
            <li>cloud hosting and file storage providers, where your account and library are kept;</li>
            <li>real-time media and network relay providers, for large rooms and connections behind strict firewalls;</li>
            <li>AI providers, for transcripts and highlight clips you request;</li>
            <li>PayPal, when you choose to pay with PayPal;</li>
            <li>e-mail delivery providers, for account and support e-mails.</li>
        </ul>
        <p>Payments, plans and support tickets are managed in our company's own admin system, which is operated by Dragon Scale Web Company. We may also disclose information if the law requires it, or to protect the rights and safety of our users and the public.</p>

        <h2 id="keep">How long we keep it</h2>
        <p>We keep your account information for as long as your account is open. Recordings and clips stay in your library until you delete them or delete your account. Payment records are kept for as long as accounting and tax rules require. Server logs are kept for a limited time for security.</p>

        <h2 id="rights">Your rights</h2>
        <p>Under the Data Privacy Act you may ask to be informed about, access, correct or delete your personal information, object to certain processing, and get a copy of your data. You can update most details yourself in Settings and delete your account there at any time. For anything else, contact us. You may also file a complaint with the National Privacy Commission.</p>

        <h2 id="cookies">Cookies</h2>
        <p>Meetly uses a small number of cookies that are needed for the site to work: to keep you signed in, to protect forms against misuse, and to remember simple preferences. We do not use advertising cookies.</p>

        <h2 id="security">Security</h2>
        <p>We use encrypted connections (HTTPS) across the site and the meeting room, store passwords only as secure hashes, and limit who on our team can access personal information. No service can promise perfect security, so please use a strong, unique password and keep it to yourself.</p>

        <h2 id="children">Children</h2>
        <p>Meetly accounts are for people aged 18 and over, or younger people with the permission and supervision of a parent, guardian or school. Students may join meetings as guests when their teacher or school invites them.</p>

        <h2 id="changes">Changes</h2>
        <p>We may update this policy as Meetly grows. If the changes are significant, we will let you know in the app or by e-mail before they take effect. The date at the top shows the latest version.</p>

        <h2 id="contact">Contact</h2>
        <p>Questions or requests about your privacy? E-mail <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or use our <a href="{{ route('contact') }}">contact form</a>.</p>
    </x-marketing.legal>
</x-layouts.marketing>
