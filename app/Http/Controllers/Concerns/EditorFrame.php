<?php

namespace App\Http\Controllers\Concerns;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The deck editor and the video editor are full-window pages of their own. Opened in the app they sit
 * inside the app's page (app/editor-frame: the side menu and the top bar every other page has) in a
 * frame, which asks for the same address with ?frame=1 and gets the editor itself.
 */
trait EditorFrame
{
    /**
     * @param  Closure(): View  $editor  the editor's own page, made only when the frame asks for it
     */
    protected function editorPage(Request $request, string $title, Closure $editor): Response
    {
        $page = $request->boolean('frame')
            ? $editor()
            : view('app.editor-frame', ['title' => $title, 'src' => $request->fullUrlWithQuery(['frame' => 1])]);

        // only Meetly's own pages may show an editor in a frame
        return response($page)
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Content-Security-Policy', "frame-ancestors 'self'");
    }
}
