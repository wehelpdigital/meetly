{{-- What every page that draws certificates needs, once: the fonts, the sheet's styles and the script that shrinks
     a text until it fits its box (window.certFit). A sheet is sized in --u: 1mm printed; in a preview box
     (.cert-scaled inside a .cert-box) a share of the box's width. --}}
@once
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link rel="stylesheet" href="{{ \App\Services\Certificates\Certificates::fontsUrl() }}">
    <style>
        .cert-box { container-type: inline-size; width: 100%; }
        .cert-sheet { --u: 1mm; position: relative; overflow: hidden; box-sizing: border-box; color: #111827; -webkit-print-color-adjust: exact; print-color-adjust: exact; flex: none; }
        .cert-scaled { --u: calc(100cqw / var(--w)); }
        .cert-sheet *, .cert-sheet *::before, .cert-sheet *::after { box-sizing: border-box; }
        .cert-frame { position: absolute; inset: 0; pointer-events: none; }
        .cert-el { position: absolute; transform-origin: center center; }
        .cert-text { display: flex; flex-direction: column; justify-content: center; overflow: hidden; overflow-wrap: anywhere; }
        .cert-text > .cert-tx { max-width: 100%; }
        .cert-image img { display: block; }
        .cert-signature { display: flex; flex-direction: column; align-items: center; text-align: center; line-height: 1.2; }
        .cert-signature .cert-sig-pic { flex: 1 1 auto; min-height: 0; width: 100%; display: flex; align-items: flex-end; justify-content: center; }
        .cert-signature .cert-sig-pic img { max-width: 100%; max-height: 100%; object-fit: contain; }
        .cert-signature .cert-sig-line { width: 100%; margin: 0.25em 0 0.3em; }
        .cert-signature .cert-sig-name { font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%; }
        .cert-signature .cert-sig-role { font-size: 0.82em; opacity: 0.75; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%; }
        .cert-seal-tx { position: absolute; display: flex; align-items: center; justify-content: center; text-align: center; padding: 4%; font-weight: 700; line-height: 1.1; letter-spacing: 0.04em; overflow: hidden; overflow-wrap: anywhere; }
            </style>
    <script>
        // A text shrinks (down to a third) until it fits its box. It shrinks by a share of its own size (a calc() on
        // the size the sheet gave it), so the same share holds on screen and on paper. data-size, when there, is
        // that size (the builder keeps it up to date); run again once the fonts have loaded.
        window.certFit = window.certFit || function (root) {
            (root || document).querySelectorAll('.cert-text').forEach((el) => {
                const tx = el.firstElementChild;
                if (!tx) return;
                if (!el.dataset.size) el.dataset.size = el.style.fontSize;
                const base = el.dataset.size;
                el.style.fontSize = base;
                let k = 1;
                let guard = 24;
                while (guard-- > 0 && k > 0.34 && (tx.scrollHeight > el.clientHeight + 1 || tx.scrollWidth > el.clientWidth + 1)) {
                    k *= 0.94;
                    el.style.fontSize = 'calc(' + base + ' * ' + k.toFixed(3) + ')';
                }
            });
        };
        document.addEventListener('DOMContentLoaded', () => {
            window.certFit();
            if (document.fonts && document.fonts.ready) document.fonts.ready.then(() => window.certFit());
            let timer = null;
            window.addEventListener('resize', () => { clearTimeout(timer); timer = setTimeout(() => window.certFit(), 120); });
            window.addEventListener('beforeprint', () => window.certFit());
        });
    </script>
@endonce
