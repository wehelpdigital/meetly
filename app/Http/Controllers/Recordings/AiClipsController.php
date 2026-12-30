<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\AiClipRun;
use App\Services\Ai\AiAskLocal;
use App\Services\Ai\AiClipFinder;
use App\Services\Ai\AiClipsRefused;
use App\Services\Ai\AiUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * AI clips in the video editor (AiClipFinder), POST {step}:
 *
 *   status  the plan has them, the AI is set up, the minutes left this month
 *   start   {seconds, subject, platform, min, max, count, language} → {run, minutes, left}
 *           (count 0: every clip good enough to post; the editor then sends the pick a few clips at a time)
 *   window  {run, from, to, lines: [[start, end, words]], pictures: [{t, jpeg}]} → {clips}
 *   pick    {run, candidates: [{id, start, end, score, title, hook, why, says}]} → {clips}
 *   captions {platform, clips: [{id, title, why, says, caption}], style: {tone, voice, goal, length,
 *           emojis, hashtags, language, extra}} → {captions: [{id, caption, hashtags}], credits}
 *
 * When no AI answered in time it says so with 503 and again: true, and the
 * browser sends the same step once more.
 *
 * With the AI on the person's computer (AiConnection::LOCAL), window, pick and
 * captions first answer {ask: {system, text, schema}}: the browser asks that AI
 * and sends the same step again with answer: its JSON.
 */
class AiClipsController extends Controller
{
    use JsonEnvelope;

    public function __invoke(Request $request, AiClipFinder $clips): JsonResponse
    {
        $user = $request->user();
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so AI clips can’t be used right now.', 403);
        }
        $step = (string) $request->input('step');
        if ($step === 'status') {
            return $this->ok($clips->forEditor($user));
        }

        $v = Validator::make($request->all(), match ($step) {
            'start' => [
                'seconds' => 'required|numeric|min:5|max:43200',
                'subject' => 'required|string|regex:/^[a-f0-9]{64}$/',
                'platform' => ['required', Rule::in(array_keys(AiClipFinder::PLATFORMS))],
                'min' => 'required|integer|min:5|max:595',
                'max' => 'required|integer|min:10|max:600',
                'count' => 'required|integer|min:'.AiClipFinder::ALL_CLIPS.'|max:'.AiClipFinder::MOST_CLIPS,
                'language' => ['nullable', Rule::in(array_keys(AiClipFinder::LANGUAGES))],
            ],
            'window' => [
                'run' => 'required|string|size:40',
                'from' => 'required|numeric|min:0',
                'to' => 'required|numeric|gt:from',
                'lines' => 'present|array|max:900',
                'lines.*' => 'array|size:3',
                'lines.*.0' => 'numeric|min:0',
                'lines.*.1' => 'numeric|min:0',
                // the editor sends lines of 240 characters at most; a longer one is cut down here (AiClipFinder), not refused
                'lines.*.2' => 'string|max:5000',
                'pictures' => 'nullable|array|max:10',
                'pictures.*.t' => 'required|numeric|min:0',
                'pictures.*.jpeg' => 'required|string|max:200000',
            ],
            'pick' => [
                'run' => 'required|string|size:40',
                'candidates' => 'required|array|min:1|max:120',
                'candidates.*.id' => 'required|integer|min:0|max:100000',
                'candidates.*.start' => 'required|numeric|min:0',
                'candidates.*.end' => 'required|numeric|min:0',
                'candidates.*.score' => 'required|integer|min:0|max:100',
                'candidates.*.title' => 'required|string|max:200',
                'candidates.*.hook' => 'nullable|string|max:400',
                'candidates.*.why' => 'nullable|string|max:400',
                'candidates.*.says' => 'nullable|string|max:1200',
            ],
            'captions' => [
                'platform' => ['required', Rule::in(array_keys(AiClipFinder::PLATFORMS))],
                'clips' => 'required|array|min:1|max:'.AiClipFinder::CAPTIONS_AT_ONCE,
                'clips.*.id' => 'required|integer|min:0|max:100000',
                'clips.*.title' => 'required|string|max:200',
                'clips.*.why' => 'nullable|string|max:400',
                'clips.*.says' => 'nullable|string|max:3000',
                'clips.*.caption' => 'nullable|string|max:2200',
                'style' => 'nullable|array',
                'style.extra' => 'nullable|string|max:300',
            ],
            default => ['step' => 'required|in:status,start,window,pick,captions'],
        } + (in_array($step, ['window', 'pick', 'captions'], true) ? ['answer' => 'nullable|array'] : []), [
            'subject.regex' => 'The video could not be told apart. Reload the editor and try again.',
            'lines.max' => 'Too many words at once: try again.',
            'pictures.*.jpeg.max' => 'A picture of the video is too big.',
            'style.extra.max' => 'Keep “anything else” to 300 characters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }

        $answer = $request->has('answer') ? (array) $request->input('answer') : null;
        try {
            if ($step === 'captions') {
                return $this->ok($clips->captions($user, $request->only(['platform', 'clips', 'style']) + ['answer' => $answer]) + ['ai' => $clips->forEditor($user)]);
            }
            if ($step === 'start') {
                $run = $clips->start($user, $request->only(['seconds', 'subject', 'platform', 'min', 'max', 'count', 'language']));

                return $this->ok(['run' => $run->token, 'minutes' => $run->minutes, 'settings' => $run->settings] + $clips->forEditor($user));
            }
            $run = AiClipRun::query()->where('token', (string) $request->input('run'))->where('user_id', $user->id)->first();
            if (! $run) {
                return $this->fail('This search for clips has ended. Start it again.', 410);
            }
            if ($step === 'window') {
                return $this->ok(['clips' => $clips->window($run, $request->only(['from', 'to', 'lines', 'pictures']) + ['answer' => $answer])]);
            }

            return $this->ok(['clips' => $clips->pick($run, (array) $request->input('candidates'), $answer)]);
        } catch (AiAskLocal $e) {
            return $this->ok(['ask' => $e->toArray()]);
        } catch (AiClipsRefused $e) {
            return $this->fail($e->getMessage(), $e->status);
        } catch (AiUnavailable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'again' => $e->again], 503);
        }
    }
}
