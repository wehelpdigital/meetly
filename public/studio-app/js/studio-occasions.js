/*
 * Meetly Studio compositor (ported from DS AXIS Studio): occasions for the video editor (Studio.R.OCCASIONS), the
 * Philippine celebrations and everyday moments a business posts about. Each
 * one is a pack: an animated frame, falling or floating things, stickers and
 * a greeting with its letters animated, put on the timeline in one click
 * (Studio.E.applyOccasion) or part by part.
 *
 * Dates come from studio-calendar.js, so the panel lists what is coming up
 * first. The tone keeps each one right for its day (from research on how
 * Filipinos and Filipino brands mark them):
 *   festive  confetti, fireworks, bouncy letters
 *   proud    civic days: ribbons and doves (RA 8491 and the NHCP keep the
 *            flag, its sun and stars, and the anthem out of ads and videos)
 *   quiet    remembrance and solemn days (Holy Week, Undas, Rizal Day,
 *            Lailatul Qadr...): no confetti, letters that only fade, no selling
 * note: the do's and don'ts shown with it ("never 'Happy Good Friday'").
 * Islamic dates follow the moon sighting, so they are "about" a date until
 * the proclamation; greetings never use calligraphy or show the Prophet.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const Cal = Studio.Cal;

    const ANIMALS = ['Rat', 'Ox', 'Tiger', 'Rabbit', 'Dragon', 'Snake', 'Horse', 'Goat', 'Monkey', 'Rooster', 'Dog', 'Pig'];
    const ELEMENTS = ['Wood', 'Wood', 'Fire', 'Fire', 'Earth', 'Earth', 'Metal', 'Metal', 'Water', 'Water'];
    const ord = (n) => n + (n % 100 >= 11 && n % 100 <= 13 ? 'th' : ['th', 'st', 'nd', 'rd'][n % 10] || 'th');
    function hijriYear(d) {
        try {
            const y = new Intl.DateTimeFormat('en-u-ca-islamic-umalqura', { year: 'numeric' }).format(d);
            return (String(y).match(/\d+/) || [''])[0];
        } catch (e) {
            return '';
        }
    }

    /** The next payday: the 15th or the last day of the month (the 30th, or the 28th/29th in February). */
    function nextPayday(today) {
        const t = Cal.day0(today || new Date());
        for (let k = 0; k < 3; k++) {
            const y = t.getFullYear(), m = t.getMonth() + k;
            const last = new Date(y, m + 1, 0).getDate();
            for (const d of [15, Math.min(30, last)]) {
                const day = new Date(y, m, d);
                if (day >= t) return day;
            }
        }
        return t;
    }
    /** The next double-day sale (9.9, 10.10, 11.11, 12.12, then 1.1...). */
    function nextDoubleDay(today) {
        const t = Cal.day0(today || new Date());
        for (let k = 0; k < 13; k++) {
            const y = t.getFullYear() + Math.floor((t.getMonth() + k) / 12), m = (t.getMonth() + k) % 12;
            const d = new Date(y, m, m + 1);
            if (d >= t) return d;
        }
        return t;
    }

    const XMAS = ['parol', 'xmas-tree', 'gift', 'santa-hat', 'bells', 'candy-cane', 'ornament', 'bibingka', 'snowflake'];

    // cat: the panel's groups. when: studio-calendar.js (null: any day). next(today): a date rule of its own.
    // fx: falling things on an effect layer; stickers: the first goes on the video with the greeting, all are offered.
    // tanim: the greeting's letter animation. sub: a second line (optional). frameColors / fxOnly: tweaks.
    R.OCCASIONS = [
        // ---- Christmas & New Year
        { key: 'ber', name: 'Ber months', cat: 'christmas', when: { md: [9, 1] }, span: 30, tone: 'festive', frame: 'xmas-lights', fx: { bokeh: 0.45 }, stickers: ['parol', 'xmas-tree', 'gift'],
            label: 'SEPTEMBER 1', head: '*Ber months* na!', tanim: { in: 'letters-pop', loop: 'bounce' }, note: 'Christmas in the Philippines starts on September 1.' },
        { key: 'simbang', name: 'Simbang Gabi', cat: 'christmas', when: { md: [12, 16] }, span: 9, tone: 'festive', frame: 'parols', fx: { stars: 0.3 }, stickers: ['parol', 'bibingka', 'candle'],
            label: 'DECEMBER 16 TO 24', head: 'Simbang *Gabi* na!', tanim: { in: 'letters-fade', loop: 'shimmer' }, note: 'Nine dawn Masses before Christmas; bibingka and puto bumbong outside the church.' },
        { key: 'nochebuena', name: 'Noche Buena', cat: 'christmas', when: { md: [12, 24] }, tone: 'festive', frame: 'garland', fx: { bokeh: 0.45 }, stickers: ['gift', 'parol', 'bibingka'],
            label: 'DECEMBER 24', head: 'Merry *Noche Buena*!', tanim: { in: 'letters-rise', loop: 'shimmer' } },
        { key: 'christmas', name: 'Christmas', cat: 'christmas', when: { md: [12, 25] }, tone: 'festive', frame: 'xmas-lights', fx: { snow: 0.35, sparkles: 0.3 }, stickers: XMAS,
            label: 'DECEMBER 25', head: 'Maligayang *Pasko*!', tanim: { in: 'letters-drop', loop: 'shimmer' }, note: 'Lead with the parol: snow alone is not a Filipino Christmas.' },
        { key: 'nye', name: "New Year's Eve", cat: 'christmas', when: { md: [12, 31] }, tone: 'festive', frame: 'ny-gold', fx: { fireworks: 0.55, glitter: 0.3 }, stickers: ['clock', 'round-fruits', 'torotot', 'party-popper'],
            label: 'DECEMBER 31', head: 'Salubungin natin ang *{next}*!', tanim: { in: 'letters-zoom', loop: 'shimmer' }, note: 'Show fireworks displays, not paputok: it is injury season.' },
        { key: 'newyear', name: 'New Year', cat: 'christmas', when: { md: [1, 1] }, tone: 'festive', frame: 'ny-gold', fx: { confetti: 0.45, fireworks: 0.35 }, stickers: ['round-fruits', 'firework', 'balloons', 'peso-coin', 'party-popper'],
            label: 'HAPPY NEW YEAR', head: 'Manigong Bagong Taon, *{year}*!', tanim: { in: 'letters-zoom', loop: 'shimmer' }, note: 'Round things mean prosperity: the 12 round fruits, polka dots, coins.' },
        { key: 'threekings', name: 'Three Kings', cat: 'christmas', when: { after: [1, 2, 0] }, tone: 'festive', frame: 'parols', fx: { stars: 0.35 }, stickers: ['crown', 'parol', 'gift'],
            label: 'FEAST OF THE THREE KINGS', head: 'Happy *Three Kings*!', tanim: { in: 'letters-fade', loop: 'shimmer' }, note: 'The Sunday from January 2 to 8: the end of the Christmas season.' },
        { key: 'cny', name: 'Chinese New Year', cat: 'christmas', when: { lunar: [1, 1] }, tone: 'festive', frame: 'cny', fx: { coins: 0.3, sparkles: 0.3 }, stickers: ['cn-lantern', 'ang-pao', 'gold-coin', 'plum'],
            label: 'YEAR OF THE {ELEMENT} {ANIMAL}', head: 'Kiong Hee *Huat Chai*!', tanim: { in: 'words-pop', loop: 'shimmer' }, note: 'Kiong Hee Huat Chai is the Hokkien most Filipino-Chinese say. No white or black envelopes, no number 4, no Japanese motifs.' },

        // ---- Faith (Lent, Easter, feasts)
        { key: 'ashwed', name: 'Ash Wednesday', cat: 'faith', when: { easter: -46 }, tone: 'quiet', frame: 'lent', fx: { motes: 0.35 }, stickers: ['cross', 'candle'],
            label: 'ASH WEDNESDAY · LENT BEGINS', head: 'Miyerkules ng *Abo*', tanim: { in: 'letters-fade' }, note: 'Violet is the colour of Lent. Keep it calm.' },
        { key: 'palmsunday', name: 'Palm Sunday', cat: 'faith', when: { easter: -7 }, tone: 'quiet', frame: 'lent', frameColors: ['#9e1b32', '#cfc56a', '#fff4d6'], fx: { motes: 0.3 }, stickers: ['palaspas', 'dove'],
            label: 'LINGGO NG PALASPAS', head: 'Blessed *Palm Sunday*', tanim: { in: 'letters-fade' }, note: 'Red is the colour of the day; the woven palaspas is its sign.' },
        { key: 'holyweek', name: 'Holy Week', cat: 'faith', when: { easter: -3 }, span: 4, tone: 'quiet', frame: 'lent', fx: { rays: 0.45, motes: 0.3 }, stickers: ['cross', 'candle', 'palaspas'],
            label: 'SEMANA SANTA', head: 'Isang mapagnilay na *Semana Santa*', tanim: { in: 'letters-fade' }, note: 'No confetti and no selling from Maundy Thursday to Black Saturday. Never "Happy Good Friday" or "Happy Holy Week".' },
        { key: 'goodfriday', name: 'Good Friday', cat: 'faith', when: { easter: -2 }, tone: 'quiet', frame: 'candles', fx: { motes: 0.3 }, stickers: ['cross', 'candle'],
            label: 'BIYERNES SANTO', head: '*Good Friday*', tanim: { in: 'letters-fade' }, note: 'Say "a solemn Good Friday", never "Happy Good Friday". Many brands go quiet or monochrome.' },
        { key: 'easter', name: 'Easter Sunday', cat: 'faith', when: { easter: 0 }, tone: 'festive', frame: 'easter', fx: { sparkles: 0.3, butterflies: 0.3 }, stickers: ['sunrise', 'lily', 'dove', 'easter-egg'],
            label: 'EASTER SUNDAY · HE IS RISEN', head: 'Happy *Easter*!', tanim: { in: 'letters-rise', loop: 'shimmer' }, note: 'White and gold; the dawn Salubong. Bunnies and eggs only as a light touch.' },
        { key: 'nazareno', name: 'Black Nazarene', cat: 'faith', when: { md: [1, 9] }, tone: 'quiet', frame: 'candles', fx: { motes: 0.3 }, stickers: ['candle'],
            label: 'JANUARY 9 · TRASLACIÓN', head: 'Feast of the *Black Nazarene*', tanim: { in: 'letters-fade' }, note: 'A day of devotion: no promos, no crowd-crush pictures.' },
        { key: 'immaculate', name: 'Immaculate Conception', cat: 'faith', when: { md: [12, 8] }, tone: 'quiet', frame: 'easter', frameColors: ['#a0c4ff', '#ffffff', '#f4c430', '#4f8a2b'], fx: { motes: 0.3 }, stickers: ['lily', 'candle'],
            label: 'DECEMBER 8', head: 'Feast of the *Immaculate Conception*', tanim: { in: 'letters-fade' } },
        { key: 'undas', name: 'Undas', cat: 'faith', when: { md: [11, 1] }, span: 2, tone: 'quiet', frame: 'candles', fx: { motes: 0.3 }, stickers: ['candle', 'bouquet'],
            label: 'NOVEMBER 1 AND 2 · UNDAS', head: 'Ngayong *Undas*, inaalala natin sila', tanim: { in: 'letters-fade' }, note: 'Never "Happy Undas" or "Happy All Souls\' Day"; no skulls, no sales that lean on the dead.' },

        // ---- Ramadan & Eid
        { key: 'ramadan', name: 'Ramadan begins', cat: 'islam', when: { hijri: [9, 1] }, approx: true, tone: 'quiet', frame: 'lanterns', fx: { crescents: 0.3, motes: 0.2 }, stickers: ['crescent-star', 'lantern', 'dates', 'mosque'],
            label: 'RAMADAN', head: 'Ramadan *Kareem*!', tanim: { in: 'letters-rise', loop: 'shimmer' }, note: 'The start follows the moon sighting: check the Bangsamoro Darul-Ifta\' or NCMF. No daytime feast pictures for people who are fasting.' },
        { key: 'qadr', name: 'Lailatul Qadr', cat: 'islam', when: { hijri: [9, 27] }, approx: true, tone: 'quiet', frame: 'lanterns', fx: { motes: 0.3, stars: 0.2 }, stickers: ['crescent-star', 'lantern'],
            label: 'LAILATUL QADR', head: 'Lailatul *Qadr*', tanim: { in: 'letters-fade' }, note: 'A night of prayer (most keep the 27th): greet without selling, no music or dance.' },
        { key: 'eidfitr', name: "Eid'l Fitr", cat: 'islam', when: { hijri: [10, 1] }, approx: true, tone: 'festive', frame: 'arch', fx: { crescents: 0.35, lanterns: 0.2 }, stickers: ['crescent-star', 'lantern', 'mosque', 'geo-star', 'okir', 'dates'],
            label: "EID'L FITR · HARI RAYA PUASA", head: 'Eid *Mubarak*!', sub: 'Taqabbal Allahu minna wa minkum', tanim: { in: 'letters-rise', loop: 'shimmer' },
            note: 'A regular holiday (RA 9177) on the date the President proclaims. Never show the Prophet; no promo codes on sacred art.' },
        { key: 'eidadha', name: "Eid'l Adha", cat: 'islam', when: { hijri: [12, 10] }, approx: true, tone: 'festive', frame: 'arch', fx: { crescents: 0.3 }, stickers: ['goat', 'crescent-star', 'mosque', 'lantern'],
            label: "EID'L ADHA · HARI RAYA HAJI", head: 'Eid *Mubarak*!', tanim: { in: 'letters-rise', loop: 'shimmer' }, note: 'A regular holiday (RA 9849). A goat or cow is fine; never show the sacrifice.' },
        { key: 'amunjadid', name: 'Amun Jadid', cat: 'islam', when: { hijri: [1, 1] }, approx: true, tone: 'quiet', frame: 'okir', fx: { crescents: 0.25 }, stickers: ['crescent-star', 'geo-star', 'okir'],
            label: 'ISLAMIC NEW YEAR', head: 'Happy *Amun Jadid* {hijri}!', tanim: { in: 'letters-fade', loop: 'shimmer' }, note: 'The first of Muharram; a Muslim holiday in BARMM (PD 1083).' },
        { key: 'maulid', name: 'Maulid un-Nabi', cat: 'islam', when: { hijri: [3, 12] }, approx: true, tone: 'quiet', frame: 'okir', fx: { lanterns: 0.25 }, stickers: ['crescent-star', 'mosque', 'okir'],
            label: 'MAULID UN-NABI', head: 'Maulid *un-Nabi*', tanim: { in: 'letters-fade', loop: 'shimmer' }, note: 'The Prophet\'s birthday: never picture him, and never call it "Muslim Christmas".' },
        { key: 'isramiraj', name: "Isra' Mi'raj", cat: 'islam', when: { hijri: [7, 27] }, approx: true, tone: 'quiet', frame: 'lanterns', fx: { stars: 0.3 }, stickers: ['crescent-star', 'mosque'],
            label: "ISRA' WAL MI'RAJ", head: "Isra' wal *Mi'raj*", tanim: { in: 'letters-fade' }, note: 'The Night Journey: no Buraq with a human face, no pictures of the Prophet.' },

        // ---- Civic days
        { key: 'edsa', name: 'EDSA People Power', cat: 'civic', when: { md: [2, 25] }, since: 1986, tone: 'proud', frame: 'ph-ribbons', fx: { doves: 0.3 }, stickers: ['dove', 'candle'],
            label: 'FEBRUARY 25 · {ORDINAL} ANNIVERSARY', head: 'Remembering *EDSA*', tanim: { in: 'words-rise' }, note: 'It can be political: stay non-partisan.' },
        { key: 'kagitingan', name: 'Araw ng Kagitingan', cat: 'civic', when: { md: [4, 9] }, tone: 'proud', frame: 'ph-ribbons', fx: { doves: 0.25 }, stickers: ['dove', 'sampaguita'],
            label: 'APRIL 9 · DAY OF VALOR', head: 'Saludo sa mga *bayani* ng Bataan', tanim: { in: 'words-rise' } },
        { key: 'labor', name: 'Labor Day', cat: 'civic', when: { md: [5, 1] }, tone: 'proud', frame: 'ph-ribbons', fx: { sparkles: 0.2 }, stickers: ['sampaguita', 'trophy'],
            label: 'MAY 1 · ARAW NG PAGGAWA', head: 'Mabuhay ang *manggagawang* Pilipino!', tanim: { in: 'words-pop', loop: 'pulse' } },
        { key: 'independence', name: 'Independence Day', cat: 'civic', when: { md: [6, 12] }, since: 1898, tone: 'proud', frame: 'ph-ribbons', fx: { doves: 0.3 }, stickers: ['ph-ribbon', 'sampaguita', 'dove'],
            label: 'JUNE 12 · {ORDINAL} ARAW NG KALAYAAN', head: 'Maligayang Araw ng *Kalayaan*!', tanim: { in: 'words-rise', loop: 'shimmer' },
            note: 'RA 8491 and the NHCP keep the flag, its sun and stars, and Lupang Hinirang out of ads: this uses blue, red and yellow ribbons, doves and sampaguita.' },
        { key: 'ninoy', name: 'Ninoy Aquino Day', cat: 'civic', when: { md: [8, 21] }, tone: 'quiet', frame: 'candles', fx: { motes: 0.25 }, stickers: ['candle', 'dove'],
            label: 'AUGUST 21', head: 'Ninoy Aquino *Day*', tanim: { in: 'letters-fade' }, note: 'A remembrance: calm and non-partisan.' },
        { key: 'heroes', name: 'National Heroes Day', cat: 'civic', when: { nth: [8, 1, -1] }, tone: 'proud', frame: 'ph-ribbons', fx: { doves: 0.25 }, stickers: ['dove', 'sampaguita'],
            label: 'NATIONAL HEROES DAY', head: 'Saludo sa mga *bayani*, noon at ngayon', tanim: { in: 'words-rise' } },
        { key: 'bonifacio', name: 'Bonifacio Day', cat: 'civic', when: { md: [11, 30] }, since: 1863, tone: 'proud', frame: 'ph-ribbons', fx: {}, stickers: [{ key: 'baybayin', text: 'Ka', colors: ['#ffffff', '#c1121f', '#ffffff'], caption: false }, 'dove'],
            label: 'NOVEMBER 30 · ARAW NI BONIFACIO', head: 'Mabuhay ang *Supremo*!', tanim: { in: 'words-rise' }, note: 'The red Katipunan banner with ᜃ (KA) is the classic sign.' },
        { key: 'rizal', name: 'Rizal Day', cat: 'civic', when: { md: [12, 30] }, tone: 'quiet', frame: 'candles', fx: { motes: 0.25 }, stickers: ['candle', 'dove'],
            label: 'DECEMBER 30 · RIZAL DAY', head: 'Ginugunita natin si *Dr. José Rizal*', tanim: { in: 'letters-fade' }, note: 'The day he was executed: never "Happy Rizal Day".' },
        { key: 'wika', name: 'Buwan ng Wika', cat: 'civic', when: { md: [8, 1] }, span: 31, tone: 'proud', frame: 'wika', fx: { baybayin: 0.4 }, stickers: ['baybayin', 'salakot', 'banderitas', 'bahay-kubo', 'jeepney'],
            label: 'AGOSTO · BUWAN NG WIKA', head: 'Maligayang *Buwan ng Wika*!', tanim: { in: 'words-rise', loop: 'wave' },
            note: 'Linggo ng Wika became the whole of August in 1997 (Proc. 1041). The baybayin is real (ᜏᜒᜃ = wika), never Latin letters dressed up.' },

        // ---- Festivals
        { key: 'sinulog', name: 'Sinulog', cat: 'festival', when: { nth: [1, 0, 3] }, tone: 'festive', frame: 'confetti', fx: { confetti: 0.35 }, stickers: ['banderitas', 'candle'],
            label: 'SINULOG · CEBU', head: 'Pit *Señor*!', tanim: { in: 'words-pop', loop: 'bounce' } },
        { key: 'atiatihan', name: 'Ati-Atihan', cat: 'festival', when: { nth: [1, 0, 3] }, tone: 'festive', frame: 'confetti', fx: { confetti: 0.35 }, stickers: ['banderitas'],
            label: 'ATI-ATIHAN · KALIBO', head: 'Hala *Bira*!', tanim: { in: 'words-pop', loop: 'bounce' }, note: 'Never blackface-style pictures of the Ati.' },
        { key: 'dinagyang', name: 'Dinagyang', cat: 'festival', when: { nth: [1, 0, 4] }, tone: 'festive', frame: 'confetti', fx: { confetti: 0.35 }, stickers: ['banderitas'],
            label: 'DINAGYANG · ILOILO', head: 'Happy *Dinagyang*!', tanim: { in: 'words-pop', loop: 'bounce' } },
        { key: 'panagbenga', name: 'Panagbenga', cat: 'festival', when: { md: [2, 1] }, span: 28, tone: 'festive', frame: 'flowers', fx: { petals: 0.4, flowers: 0.3 }, stickers: ['rose', 'sampaguita'],
            label: 'PANAGBENGA · BAGUIO', head: 'Happy *Panagbenga*!', tanim: { in: 'letters-pop', loop: 'swing' } },
        { key: 'pahiyas', name: 'Pahiyas', cat: 'festival', when: { md: [5, 15] }, tone: 'festive', frame: 'banderitas', fx: { confetti: 0.25 }, stickers: ['kiping', 'palay', 'salakot'],
            label: 'PAHIYAS · LUCBAN', head: 'Happy *Pahiyas*!', tanim: { in: 'letters-pop', loop: 'bounce' }, note: 'Lucban\'s thanks to San Isidro Labrador, patron of farmers: kiping and harvest.' },
        { key: 'kadayawan', name: 'Kadayawan', cat: 'festival', when: { nth: [8, 0, 3] }, tone: 'festive', frame: 'flowers', frameColors: ['#c77dff', '#ffd166', '#8e44ad', '#ffffff', '#6b8e23'], fx: { petals: 0.3 }, stickers: ['mango', 'kiping'],
            label: 'KADAYAWAN · DAVAO', head: 'Madayaw! Happy *Kadayawan*!', tanim: { in: 'words-pop', loop: 'bounce' } },
        { key: 'masskara', name: 'MassKara', cat: 'festival', when: { nth: [10, 0, 4] }, tone: 'festive', frame: 'confetti', fx: { confetti: 0.45, glitter: 0.3 }, stickers: ['party-popper', 'firework', 'crown'],
            label: 'MASSKARA · BACOLOD', head: 'Happy *MassKara*!', tanim: { in: 'letters-pop', loop: 'colors' } },
        { key: 'fiesta', name: 'Town fiesta', cat: 'festival', when: null, tone: 'festive', frame: 'banderitas', fx: { confetti: 0.3 }, stickers: ['banderitas', 'pancit', 'jeepney'],
            label: 'PISTA NG BAYAN', head: 'Happy *Fiesta*!', tanim: { in: 'words-pop', loop: 'bounce' } },
        { key: 'halloween', name: 'Halloween', cat: 'festival', when: { md: [10, 31] }, tone: 'festive', frame: 'halloween', fx: { bats: 0.3, embers: 0.2 }, stickers: ['pumpkin', 'bat'],
            label: 'OCTOBER 31', head: 'Happy *Halloween*!', tanim: { in: 'letters-drop', loop: 'jitter' }, note: 'Spooky fun on the 31st, then quiet for Undas on November 1.' },

        // ---- Family & love
        { key: 'valentines', name: "Valentine's Day", cat: 'family', when: { md: [2, 14] }, tone: 'festive', frame: 'hearts', fx: { hearts: 0.45, petals: 0.3 }, stickers: ['heart', 'love-letter', 'rose'],
            label: 'FEBRUARY 14', head: 'Happy *Hearts* Day!', tanim: { in: 'letters-pop', loop: 'pulse' }, note: 'Include friends and family too, not only couples.' },
        { key: 'womens', name: "Women's Month", cat: 'family', when: { md: [3, 1] }, span: 31, tone: 'festive', frame: 'flowers', fx: { petals: 0.3 }, stickers: ['rose', 'heart'],
            label: 'MARCH · WOMEN\'S MONTH', head: 'Happy *Women\'s* Month!', tanim: { in: 'letters-rise', loop: 'shimmer' } },
        { key: 'mothers', name: "Mother's Day", cat: 'family', when: { nth: [5, 0, 2] }, tone: 'festive', frame: 'flowers', fx: { petals: 0.35, hearts: 0.2 }, stickers: ['heart', 'rose', 'bouquet'],
            label: 'MOTHER\'S DAY', head: 'Happy *Mother\'s* Day, Nanay!', tanim: { in: 'letters-rise', loop: 'pulse' }, note: 'Gentle words: some are grieving a mother.' },
        { key: 'fathers', name: "Father's Day", cat: 'family', when: { nth: [6, 0, 3] }, tone: 'festive', frame: 'brand', frameColors: ['#1f3a5f', '#c19a6b', '#ffffff'], fx: { sparkles: 0.2 }, stickers: ['trophy', 'crown'],
            label: 'FATHER\'S DAY', head: 'Happy *Father\'s* Day, Tatay!', tanim: { in: 'words-pop', loop: 'pulse' } },
        { key: 'teachers', name: "Teachers' Day", cat: 'family', when: { md: [10, 5] }, tone: 'festive', frame: 'graduation', fx: { stars: 0.25 }, stickers: ['grad-cap', 'trophy', 'check'],
            label: 'OCTOBER 5 · NATIONAL TEACHERS\' DAY', head: 'Salamat, *Guro*!', tanim: { in: 'letters-pop', loop: 'shimmer' } },
        { key: 'birthday', name: 'Birthday', cat: 'family', when: null, tone: 'festive', frame: 'birthday', fx: { confetti: 0.4, balloons: 0.25 }, stickers: ['cake', 'balloons', 'party-popper', 'pancit', 'gift'],
            label: 'HAPPY BIRTHDAY', head: 'Maligayang *Kaarawan*!', tanim: { in: 'letters-drop', loop: 'colors' }, note: 'Pancit for a long life.' },

        // ---- Farm & seasons
        { key: 'farmers', name: "Farmers' Month", cat: 'farm', when: { md: [5, 1] }, span: 31, tone: 'proud', frame: 'harvest', fx: { rice: 0.35, greenleaves: 0.2 }, stickers: ['palay', 'salakot', 'sprout', 'bahay-kubo'],
            label: 'MAY · FARMERS\' AND FISHERFOLK MONTH', head: 'Salamat, mga *magsasaka* at mangingisda!', tanim: { in: 'words-rise', loop: 'wave' } },
        { key: 'rice', name: 'Rice Awareness Month', cat: 'farm', when: { md: [11, 1] }, span: 30, tone: 'proud', frame: 'harvest', fx: { rice: 0.4 }, stickers: ['palay', 'sprout'],
            label: 'NOVEMBER · NATIONAL RICE AWARENESS MONTH', head: 'Be *RICEponsible*!', tanim: { in: 'letters-pop', loop: 'wave' } },
        { key: 'harvest', name: 'Harvest time', cat: 'farm', when: null, tone: 'festive', frame: 'harvest', fx: { rice: 0.3, greenleaves: 0.2 }, stickers: ['palay', 'sprout', 'salakot', 'mango'],
            label: 'ANIHAN NA', head: 'Masaganang *ani*!', tanim: { in: 'words-rise', loop: 'wave' } },
        { key: 'summer', name: 'Summer', cat: 'farm', when: { md: [3, 15] }, span: 75, approx: true, tone: 'festive', frame: 'summer', fx: { bubbles: 0.3 }, stickers: ['sun', 'mango', 'vinta'],
            label: 'SUMMER', head: 'Summer *na*!', tanim: { in: 'letters-drop', loop: 'bounce' } },
        { key: 'rainy', name: 'Rainy season', cat: 'farm', when: { md: [6, 1] }, span: 120, approx: true, tone: 'quiet', frame: 'rainy', fx: { rain: 0.5 }, stickers: ['sprout'],
            label: 'TAG-ULAN', head: 'Ingat sa *ulan*, mga kaibigan!', tanim: { in: 'letters-fade' }, note: 'No sales or jokes while a storm signal is up.' },
        { key: 'graduation', name: 'Graduation', cat: 'farm', when: { md: [3, 20] }, span: 25, approx: true, tone: 'festive', frame: 'graduation', fx: { confetti: 0.3, stars: 0.2 }, stickers: ['grad-cap', 'trophy', 'stars-rating'],
            label: 'CONGRATULATIONS, GRADUATES', head: '*Padayon*, graduates!', tanim: { in: 'letters-pop', loop: 'shimmer' }, note: 'Most graduation rites are from late March to early April.' },
        { key: 'school', name: 'Back to school', cat: 'farm', when: { md: [6, 8] }, span: 10, approx: true, tone: 'festive', frame: 'confetti', fx: { stars: 0.2 }, stickers: ['grad-cap', 'check'],
            label: 'BALIK-ESKWELA', head: 'Back to *school*!', tanim: { in: 'words-pop', loop: 'bounce' }, note: 'DepEd opened SY 2026–2027 on June 8; the next date is set each year.' },

        // ---- Everyday business
        { key: 'payday', name: 'Payday', cat: 'everyday', next: nextPayday, tone: 'festive', frame: 'marquee', fx: { money: 0.35, coins: 0.25 }, stickers: ['peso-coin', 'burst', 'price-tag'],
            label: 'PAYDAY', head: '*Sweldo* na!', tanim: { in: 'letters-drop', loop: 'bounce' } },
        { key: 'doubleday', name: 'Double-day sale', cat: 'everyday', next: nextDoubleDay, tone: 'festive', frame: 'marquee', fx: { confetti: 0.3 }, stickers: [{ key: 'burst', text: '{DD} SALE' }, 'price-tag', 'arrow-down'],
            label: '{DD} SALE', head: 'Big deals on *{DD}*!', tanim: { in: 'letters-pop', loop: 'colors' }, note: 'Don\'t use the shopping apps\' names or logos.' },
        { key: 'sale', name: 'Sale', cat: 'everyday', when: null, tone: 'festive', frame: 'marquee', fx: { confetti: 0.25 }, stickers: ['burst', 'price-tag', 'arrow-down'],
            label: 'LIMITED TIME', head: 'The *sale* is on!', tanim: { in: 'letters-pop', loop: 'colors' } },
        { key: 'launch', name: 'Something new', cat: 'everyday', when: null, tone: 'festive', frame: 'neon', fx: { sparkles: 0.4 }, stickers: ['burst', 'ribbon', 'live'],
            label: 'JUST IN', head: 'Something *new* is here!', tanim: { in: 'scramble', loop: 'neon' } },
        { key: 'thanks', name: 'Thank you & milestones', cat: 'everyday', when: null, tone: 'festive', frame: 'ny-gold', fx: { confetti: 0.35, glitter: 0.3 }, stickers: ['trophy', 'like', 'stars-rating', 'heart'],
            label: 'MARAMING SALAMAT', head: 'Salamat sa *suporta*!', tanim: { in: 'words-pop', loop: 'shimmer' } },
        { key: 'gamenight', name: 'Game night', cat: 'everyday', when: null, tone: 'festive', frame: 'neon', frameColors: ['#8b5cf6', '#22d3ee'], fx: { sparkles: 0.3 }, stickers: ['crown', 'trophy', { key: 'emoji', text: '🎮' }],
            label: 'TONIGHT', head: 'Game *night*!', tanim: { in: 'letters-drop', loop: 'neon' } },
    ];

    R.OCCASION_CATS = {
        soon: 'Coming up', christmas: 'Christmas & New Year', faith: 'Faith', islam: 'Ramadan & Eid', civic: 'Civic & Wika',
        festival: 'Festivals', family: 'Family & love', farm: 'Farm & seasons', everyday: 'Everyday',
    };

    R.occasion = (key) => R.OCCASIONS.find((o) => o.key === key) || null;

    /** When it next falls: { date, days, text } (Studio.Cal.whenText) or null for any day. */
    R.occasionWhen = function (o, today) {
        const d = o.next ? o.next(today) : o.when ? Cal.nextOf(o, today) : null;
        return d ? Cal.whenText(d, o.span || 1, o.approx, today) : null;
    };

    /** The words of an occasion with its date filled in ({year}, {next}, {ORDINAL}, {ANIMAL}, {hijri}, {DD}, {brand}). */
    R.occasionText = function (o, text, today, brand) {
        const w = R.occasionWhen(o, today);
        const d = w ? w.date : (today || new Date());
        const y = d.getFullYear();
        const z = ((y - 2020) % 12 + 12) % 12;
        return String(text || '')
            .replace(/\{year\}/g, String(y))
            .replace(/\{next\}/g, String(y + 1))
            .replace(/\{ordinal\}/gi, (m) => (o.since ? (m === '{ORDINAL}' ? ord(y - o.since).toUpperCase() : ord(y - o.since)) : ''))
            .replace(/\{ANIMAL\}/g, ANIMALS[z].toUpperCase())
            .replace(/\{ELEMENT\}/g, ELEMENTS[((y - 4) % 10 + 10) % 10].toUpperCase())
            .replace(/\{hijri\}/g, hijriYear(d))
            .replace(/\{DD\}/g, (d.getMonth() + 1) + '.' + d.getDate())
            .replace(/\{brand\}/g, brand || 'kaibigan')
            .replace(/ {2,}/g, ' ')
            .trim();
    };

    /** Occasions in the order the panel lists them: dated ones by how soon, then the any-day ones. */
    R.occasionsSorted = function (cat, today) {
        const list = R.OCCASIONS.filter((o) => !cat || cat === 'soon' ? !!(o.when || o.next) : o.cat === cat).map((o) => ({ o, w: R.occasionWhen(o, today) }));
        list.sort((a, b) => (a.w ? a.w.days : 9999) - (b.w ? b.w.days : 9999));
        return list;
    };
})();
