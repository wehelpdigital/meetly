<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\CertificateDesign;
use App\Models\MeetRoom;
use App\Services\Certificates\CertificateArt;
use App\Services\Certificates\Certificates;
use App\Services\Media\MediaStorage;
use App\Support\JoinBrand;
use App\Support\LiveList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Certificates of attendance (every plan; App\Services\Certificates\Certificates):
 *
 *   index    the account's designs as cards, a new one from a template on any paper, the certificates given (10 a page, searched in place)
 *   store    a new design from a template (paper, portrait or landscape, or a custom size in mm or inches)
 *   edit     the builder: the page at its true shape, elements to drag and resize, their settings
 *   update   saves the builder's design (JSON)
 *   copy / destroy   a copy to change; deleting (not while a meeting gives certificates with it)
 *   picture  a picture for a design (a signature, a background, an image): in the owner's media
 *   preview  the design filled in with made-up details, ready to print
 *
 *   show     /c/{code} (no login, never in search): a certificate is genuine, with its page to print (find: /c?code=…)
 *   print    /c/{code}/print: the page alone at its paper size, for "Print" or "Save as PDF"
 */
class CertificatesController extends Controller
{
    /** Certificates given, a page. */
    private const GIVEN_PER_PAGE = 10;

    public function index(Request $request): View|Response
    {
        $user = $request->user();
        $search = LiveList::search($request);
        $designs = CertificateDesign::where('user_id', $user->id)->latest('updated_at')->get();
        $sample = Certificates::sampleValues($user);
        $logo = $user->brandSettings()['logoPath'] ?? null;
        $templates = collect(Certificates::templates())->map(function (array $t, string $key) use ($sample, $logo) {
            [$w, $h] = Certificates::size('a4', $t['orientation']);
            $page = ['w' => $w, 'h' => $h, 'logo' => $logo] + Certificates::normalize(Certificates::fromTemplate($key, $w, $h), 0);

            return ['key' => $key, 'name' => $t['name'], 'orientation' => $t['orientation'], 'sheet' => Certificates::sheet($page, $sample)];
        });

        // the ones given, newest first, 10 a page, searched by name, meeting or code (in place: fragment "given")
        $given = Certificate::where('user_id', $user->id)->tap(fn (Builder $q) => LiveList::whereWords($q, $search, ['name', 'event', 'code']))
            ->latest('id')->paginate(self::GIVEN_PER_PAGE)->withQueryString();

        return LiveList::respond($request, view('certificates.index', [
            'designs' => $designs->map(fn (CertificateDesign $d) => [
                'model' => $d,
                'paper' => Certificates::paperLabel($d),
                'sheet' => Certificates::sheet($d->page() + ['logo' => $logo], $sample),
            ]),
            'templates' => $templates,
            'papers' => Certificates::PAPERS,
            'given' => $given,
            'anyGiven' => $search === '' ? $given->total() > 0 : Certificate::where('user_id', $user->id)->exists(),
            'search' => $search,
            'canAdd' => $designs->count() < CertificateDesign::MAX_PER_ACCOUNT,
        ]), 'given');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validateWithBag('design', [
            'template' => ['required', Rule::in(array_keys(Certificates::templates()))],
            'paper' => ['required', Rule::in(array_keys(Certificates::PAPERS))],
            'orientation' => ['required', 'in:portrait,landscape'],
            'unit' => ['exclude_unless:paper,custom', 'required', 'in:mm,in'],
            'width' => ['exclude_unless:paper,custom', 'required', 'numeric', 'min:1', 'max:600'],
            'height' => ['exclude_unless:paper,custom', 'required', 'numeric', 'min:1', 'max:600'],
        ], [
            'width.required' => 'Type the width of your paper.',
            'height.required' => 'Type the height of your paper.',
        ]);
        if (CertificateDesign::where('user_id', $user->id)->count() >= CertificateDesign::MAX_PER_ACCOUNT) {
            return back()->with('error', 'You can keep up to '.CertificateDesign::MAX_PER_ACCOUNT.' designs. Delete one you no longer use first.');
        }
        $inch = ($data['unit'] ?? 'mm') === 'in' ? 25.4 : 1;
        if ($data['paper'] === 'custom') {
            foreach (['width', 'height'] as $side) {
                if (Certificates::MIN_MM - 0.05 > $data[$side] * $inch || Certificates::MAX_MM + 0.05 < $data[$side] * $inch) {
                    return back()->withInput()->withErrors([$side => 'A page is from '.Certificates::MIN_MM.' mm (2 in) to '.Certificates::MAX_MM.' mm (23.6 in) each way.'], 'design');
                }
            }
        }
        [$w, $h] = Certificates::size($data['paper'], $data['orientation'], isset($data['width']) ? $data['width'] * $inch : null, isset($data['height']) ? $data['height'] * $inch : null);
        $template = Certificates::templates()[$data['template']];
        $design = CertificateDesign::create([
            'user_id' => $user->id,
            'name' => $template['name'],
            'paper' => $data['paper'],
            'orientation' => $data['paper'] === 'custom' ? ($w >= $h ? 'landscape' : 'portrait') : $data['orientation'],
            'width_mm' => $w,
            'height_mm' => $h,
            'design' => Certificates::normalize(Certificates::fromTemplate($data['template'], $w, $h), $user->id),
        ]);

        return redirect()->route('certificates.designs.edit', $design->id);
    }

    public function edit(Request $request, int $design): View
    {
        $user = $request->user();
        $model = $this->own($request, $design);
        $art = CertificateArt::all();

        return view('certificates.builder', [
            'design' => $model,
            'config' => [
                'id' => $model->id,
                'name' => $model->name,
                'paper' => $model->paper,
                'orientation' => $model->orientation,
                'w' => $model->width_mm,
                'h' => $model->height_mm,
                'page' => (array) $model->design,
                'papers' => collect(Certificates::PAPERS)->map(fn (array $p, string $key) => ['key' => $key, 'label' => $p[0], 'w' => $p[1], 'h' => $p[2]])->values(),
                'fonts' => collect(Certificates::FONTS)->map(fn (array $f, string $key) => ['key' => $key, 'label' => $f[0], 'css' => $f[1]])->values(),
                'frames' => collect(CertificateArt::FRAMES)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'html' => $art['frames'][$key]])->values(),
                'seals' => collect(CertificateArt::SEALS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'html' => $art['seals'][$key], 'text' => CertificateArt::SEAL_TEXT[$key]])->values(),
                'fields' => Certificates::MERGE_FIELDS,
                'sample' => Certificates::sampleValues($user),
                'logoUrl' => MediaStorage::assetUrl($user->brandSettings()['logoPath'] ?? null),
                'assetUrl' => route('media.asset'),
                'maxElements' => Certificates::MAX_ELEMENTS,
                'routes' => [
                    'save' => route('certificates.designs.update', $model->id),
                    'picture' => route('certificates.pictures'),
                    'preview' => route('certificates.designs.preview', $model->id),
                    'index' => route('certificates.index'),
                    'brand' => route('settings.index').'#brand',
                ],
            ],
        ]);
    }

    public function update(Request $request, int $design): JsonResponse
    {
        $model = $this->own($request, $design);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'paper' => ['required', Rule::in(array_keys(Certificates::PAPERS))],
            'orientation' => ['required', 'in:portrait,landscape'],
            'w' => ['required', 'numeric', 'min:'.Certificates::MIN_MM, 'max:'.Certificates::MAX_MM],
            'h' => ['required', 'numeric', 'min:'.Certificates::MIN_MM, 'max:'.Certificates::MAX_MM],
            'page' => ['required', 'array'],
            'page.elements' => ['nullable', 'array', 'max:'.Certificates::MAX_ELEMENTS],
        ], [
            'name.required' => 'Give the design a name.',
            'page.elements.max' => 'A design can have up to '.Certificates::MAX_ELEMENTS.' things on it.',
            'w.min' => 'A page is at least '.Certificates::MIN_MM.' mm wide.',
            'h.min' => 'A page is at least '.Certificates::MIN_MM.' mm tall.',
        ]);
        [$w, $h] = Certificates::size($data['paper'], $data['orientation'], (float) $data['w'], (float) $data['h']);
        $model->forceFill([
            'name' => trim($data['name']),
            'paper' => $data['paper'],
            'orientation' => $data['paper'] === 'custom' ? ($w >= $h ? 'landscape' : 'portrait') : $data['orientation'],
            'width_mm' => $w,
            'height_mm' => $h,
            'design' => Certificates::normalize((array) $request->input('page'), (int) $request->user()->id),
        ])->save();

        return response()->json(['message' => 'Saved.', 'page' => $model->design, 'w' => $w, 'h' => $h]);
    }

    public function copy(Request $request, int $design): RedirectResponse
    {
        $model = $this->own($request, $design);
        if (CertificateDesign::where('user_id', $model->user_id)->count() >= CertificateDesign::MAX_PER_ACCOUNT) {
            return back()->with('error', 'You can keep up to '.CertificateDesign::MAX_PER_ACCOUNT.' designs. Delete one you no longer use first.');
        }
        $copy = $model->replicate();
        $copy->name = Str::limit($model->name, 72, '').' (copy)';
        $copy->save();

        return redirect()->route('certificates.designs.edit', $copy->id)->with('success', 'Copy made. Change it as you like.');
    }

    public function destroy(Request $request, int $design): RedirectResponse
    {
        $model = $this->own($request, $design);
        $using = MeetRoom::active()->forUser($model->user_id)->whereNotNull('certificates')->get(['id', 'title', 'certificates'])
            ->filter(fn (MeetRoom $room) => Certificates::settings($room)['on'] && Certificates::settings($room)['designId'] === $model->id);
        if ($using->isNotEmpty()) {
            return back()->with('error', '“'.$using->first()->title.'”'.($using->count() > 1 ? ' and '.($using->count() - 1).' more' : '').' give certificates with this design. Pick another design there first.');
        }
        $model->delete();

        return redirect()->route('certificates.index')->with('success', '“'.$model->name.'” deleted. Certificates already given with it stay as they are.');
    }

    public function picture(Request $request): JsonResponse
    {
        $data = $request->validate([
            'picture' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], [
            'picture.image' => 'Pick a picture: JPG, PNG or WebP.',
            'picture.mimes' => 'Pick a picture: JPG, PNG or WebP.',
            'picture.max' => 'A picture can be up to 4 MB.',
        ]);
        $file = $data['picture'];
        $path = MediaStorage::newPath((int) $request->user()->id, $file->extension() === 'jpeg' ? 'jpg' : $file->extension(), 'certificates');
        MediaStorage::putBytes($path, (string) file_get_contents($file->getRealPath()), $file->getMimeType());

        return response()->json(['path' => $path, 'url' => MediaStorage::assetUrl($path)]);
    }

    public function preview(Request $request, int $design): Response
    {
        $model = $this->own($request, $design);
        $user = $request->user();

        return response()->view('certificates.print', [
            'title' => $model->name.' (preview)',
            'sheets' => [Certificates::sheet($model->page() + ['logo' => $user->brandSettings()['logoPath'] ?? null], Certificates::sampleValues($user))],
            'back' => route('certificates.designs.edit', $model->id),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    // ------------------------------------------------------------------
    // Anyone with the code
    // ------------------------------------------------------------------

    public function show(string $code): Response
    {
        $certificate = $this->byCode($code);
        $owner = $certificate?->user;

        return response()->view('certificates.show', [
            'certificate' => $certificate,
            'brand' => JoinBrand::for($owner),
            'issuer' => $owner ? (string) ($owner->brandSettings()['name'] ?: $owner->name) : null,
            'sheet' => $certificate && ! $certificate->isRevoked() ? Certificates::sheet($certificate->snapshot, Certificates::values($certificate)) : null,
            'code' => $certificate?->code ?? strtoupper($code),
        ], $certificate ? 200 : 404)->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** /c?code=…: the code someone typed, to its page. */
    public function find(Request $request): RedirectResponse|Response
    {
        $code = Certificates::normalizeCode((string) $request->query('code', ''));

        return $code ? redirect()->route('certificates.show', $code) : $this->show(mb_substr((string) $request->query('code', ''), 0, 20));
    }

    public function print(string $code): Response
    {
        $certificate = $this->byCode($code);
        abort_if(! $certificate || $certificate->isRevoked(), 404);

        return response()->view('certificates.print', [
            'title' => 'Certificate · '.$certificate->name,
            'sheets' => [Certificates::sheet($certificate->snapshot, Certificates::values($certificate))],
            'back' => $certificate->url(),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    // ------------------------------------------------------------------

    private function own(Request $request, int $id): CertificateDesign
    {
        return CertificateDesign::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function byCode(string $code): ?Certificate
    {
        $normal = Certificates::normalizeCode($code);

        return $normal ? Certificate::with('user')->where('code', $normal)->first() : null;
    }
}
